<?php

declare(strict_types=1);

namespace bapersbw\OpenApi;

use BackedEnum;
use bapersbw\Attributes\AllowAnonymous;
use bapersbw\Attributes\Authorize;
use bapersbw\Attributes\Body;
use bapersbw\Attributes\Paginated;
use bapersbw\Attributes\Returns;
use bapersbw\Attributes\Route;
use bapersbw\DataTable\Column;
use bapersbw\DataTable\ColumnType;
use bapersbw\DataTable\DataTable;
use bapersbw\DataTable\Page;
use bapersbw\DataTable\TableQuery;
use bapersbw\Http\Response;
use bapersbw\ModuleMap;
use DateTimeInterface;
use JsonSerializable;
use LogicException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use stdClass;
use UnitEnum;

/**
 * Builds an OpenAPI 3.1 document from the code, so the API description can't
 * drift from what the router serves (`php bin/console openapi:generate`).
 *
 * What it reads:
 *   config/modules.php        paths: "/<map key>" + each #[Route] path
 *   {name:regex}              path parameters, typed from the handler argument
 *   #[AllowAnonymous]         no sign-in needed; otherwise OAuth2 with the
 *                             module's scope (platform modules: no scope)
 *   #[Authorize]              listed in the description and as x-authorize
 *   return type               the 200 response; `@return list<X>` for arrays
 *   #[Returns] / #[Body]      responses and request bodies the types can't say
 *   #[Paginated]              the list's query parameters; `@return Page<X>` its response
 *   docblocks                 summary (first paragraph) and description
 *
 * Response classes become schemas the way {@see Response::json()} serialises
 * them: public properties, snake_case keys, DateTime as date-time strings,
 * backed enums by value.
 */
final class OpenApiGenerator
{
    private const PARAMETER = '/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::((?:[^{}]|\{[^{}]*\})+))?\}/';

    /** @var array<string, array<string, mixed>|stdClass> component name => schema */
    private array $schemas = [];

    /** @var array<string, string> "class|mode" => component name */
    private array $schemaNames = [];

    /** @var array<string, true> */
    private array $operationIds = [];

    /** @var array<string, array<string, string>> file => lowercased alias => class */
    private array $uses = [];

    public function __construct(
        private readonly string $title = 'Webservice API',
        private readonly string $version = '1.0.0',
        private readonly ?string $server = null,
    ) {
    }

    /**
     * @param array<string, class-string> $modules map key => webservice class
     * @return array<string, mixed>
     */
    public function generate(array $modules): array
    {
        $this->schemas = [];
        $this->schemaNames = [];
        $this->operationIds = [];

        $paths = [];
        $tags = [];
        $scopes = [];

        foreach ($modules as $key => $class) {
            $key = strtolower($key);
            $module = ModuleMap::moduleOf($key);
            $platform = ModuleMap::isPlatform($class);
            if (!$platform) {
                $scopes[$module] = "Call the {$module} module.";
            }

            $reflection = new ReflectionClass($class);
            $classDoc = self::doc($reflection->getDocComment());
            $tags[] = array_filter(['name' => $key, 'description' => $classDoc['summary']]);

            $classPolicies = self::instances($reflection->getAttributes(Authorize::class));
            $classAnonymous = $reflection->getAttributes(AllowAnonymous::class) !== [];

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                foreach (self::instances($method->getAttributes(Route::class)) as $route) {
                    /** @var Route $route */
                    if ($route->method === 'HEAD') {
                        continue;
                    }
                    $relative = rtrim('/' . trim($route->path, '/'), '/');
                    $path = '/' . $key . (string) preg_replace(self::PARAMETER, '{$1}', $relative);

                    $verb = strtolower($route->method);
                    if (isset($paths[$path][$verb])) {
                        continue; // the router serves the first match only
                    }

                    $policies = array_merge($classPolicies, self::instances($method->getAttributes(Authorize::class)));
                    $anonymous = $classAnonymous || $method->getAttributes(AllowAnonymous::class) !== [];

                    $paths[$path][$verb] = $this->operation(
                        $key,
                        $method,
                        $route,
                        $relative,
                        $policies,
                        $anonymous,
                        $platform ? null : $module,
                    );
                }
            }
        }

        ksort($this->schemas);
        $this->schemas['Error'] = self::errorSchema();

        $document = [
            'openapi' => '3.1.0',
            'info' => ['title' => $this->title, 'version' => $this->version],
        ];
        if ($this->server !== null && $this->server !== '') {
            $document['servers'] = [['url' => $this->server]];
        }
        $document['tags'] = $tags;
        $document['paths'] = $paths === [] ? new stdClass() : $paths;
        $document['components'] = [
            'schemas' => $this->schemas,
            'responses' => self::errorResponses(),
            'securitySchemes' => ['oauth2' => $this->securityScheme($scopes)],
        ];

        return $document;
    }

    /**
     * The documents published for a module map, name => [title, modules]:
     *
     *   api        every module (reference, Swagger UI)
     *   platform   login, oauth, org: for the shared sign-in code
     *   <module>   one app module with its submodules, nothing else
     *
     * Used for docs/openapi/<name>.json and, in development, /openapi/<name>.
     *
     * @param array<string, class-string> $modules
     * @return array<string, array{0: string, 1: array<string, class-string>}>
     */
    public static function documents(array $modules): array
    {
        $platform = array_filter($modules, ModuleMap::isPlatform(...));
        $apps = array_diff_key($modules, $platform);

        $documents = [
            'api' => ['Webservice API', $modules],
            'platform' => ['Webservice API: platform', $platform],
        ];
        foreach (ModuleMap::names($apps) as $module) {
            $name = (string) preg_replace('/[^a-z0-9_-]/', '-', $module);
            if (isset($documents[$name])) {
                throw new LogicException("An app module named [{$module}] would overwrite {$name}.json; rename it.");
            }
            $documents[$name] = [
                "Webservice API: {$module}",
                array_filter($apps, static fn (string $key) => ModuleMap::moduleOf($key) === $module, ARRAY_FILTER_USE_KEY),
            ];
        }

        return $documents;
    }

    /** The document as committed: pretty JSON with a trailing newline. */
    public static function toJson(array $document): string
    {
        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param list<Authorize> $policies
     * @return array<string, mixed>
     */
    private function operation(
        string $key,
        ReflectionMethod $method,
        Route $route,
        string $relativePath,
        array $policies,
        bool $anonymous,
        ?string $scope,
    ): array {
        $context = $method->getDeclaringClass();
        $doc = self::doc($method->getDocComment());

        $operation = ['tags' => [$key]];
        if ($doc['summary'] !== '') {
            $operation['summary'] = $doc['summary'];
        }

        $description = $doc['description'];
        if ($policies !== []) {
            $list = implode(', ', array_map(static fn (Authorize $a) => '`' . self::policyLabel($a) . '`', $policies));
            $description = trim($description . "\n\nAuthorization: " . $list);
        }
        if ($description !== '') {
            $operation['description'] = $description;
        }
        $operation['operationId'] = $this->operationId($key, $method->getName(), $route->method);

        // Path parameters, typed like the Kernel casts them.
        $parameters = [];
        $typed = false;
        preg_match_all(self::PARAMETER, $relativePath, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $type = null;
            foreach ($method->getParameters() as $p) {
                if ($p->getName() === $m[1] && $p->getType() instanceof ReflectionNamedType) {
                    $type = $p->getType()->getName();
                }
            }
            $schema = match ($type) {
                'int' => ['type' => 'integer'],
                'float' => ['type' => 'number'],
                'bool' => ['type' => 'boolean'],
                default => ['type' => 'string'],
            };
            $typed = $typed || in_array($type, ['int', 'float', 'bool'], true);
            if (isset($m[2]) && $m[2] !== '' && $schema['type'] === 'string') {
                $schema['pattern'] = '^' . $m[2] . '$';
            }
            $parameters[] = ['name' => $m[1], 'in' => 'path', 'required' => true, 'schema' => $schema];
        }
        $paginated = self::instances($method->getAttributes(Paginated::class))[0] ?? null;
        $queryParameters = $paginated instanceof Paginated ? self::tableParameters(self::dataTable($paginated->table)) : [];
        if ($parameters !== [] || $queryParameters !== []) {
            $operation['parameters'] = [...$parameters, ...$queryParameters];
        }

        $body = self::instances($method->getAttributes(Body::class))[0] ?? null;
        if ($body instanceof Body) {
            $operation['requestBody'] = array_filter([
                'description' => $body->description,
                'required' => true,
                'content' => [$body->contentType => ['schema' => $this->classSchema($body->class, 'input')]],
            ], static fn ($v) => $v !== '');
        }

        $responses = $this->successResponses($method, $context, $doc['return']);
        if ($typed) {
            $responses['400'] = ['$ref' => '#/components/responses/BadRequest'];
        }
        if (!$anonymous) {
            $responses['401'] = ['$ref' => '#/components/responses/Unauthorized'];
            $responses['403'] = ['$ref' => '#/components/responses/Forbidden'];
        }
        if ($parameters !== []) {
            $responses['404'] = ['$ref' => '#/components/responses/NotFound'];
        }
        if ($body instanceof Body || $paginated instanceof Paginated) {
            $responses['422'] = ['$ref' => '#/components/responses/ValidationFailed'];
        }
        $operation['responses'] = $responses;

        // Anonymous routes may still read an optional caller, so a token is allowed.
        $operation['security'] = $anonymous
            ? [new stdClass(), ['oauth2' => []]]
            : [['oauth2' => $scope === null ? [] : [$scope]]];

        if ($policies !== []) {
            $operation['x-authorize'] = array_map(
                static fn (Authorize $a) => ['policy' => $a->policy, 'arguments' => $a->arguments],
                $policies,
            );
        }

        return $operation;
    }

    /** @return array<string, array<string, mixed>> */
    private function successResponses(ReflectionMethod $method, ReflectionClass $context, ?string $docReturn): array
    {
        $declared = self::instances($method->getAttributes(Returns::class));
        if ($declared !== []) {
            $responses = [];
            foreach ($declared as $returns) {
                /** @var Returns $returns */
                $response = ['description' => $returns->description !== '' ? $returns->description : self::statusText($returns->status)];
                if ($returns->class !== null) {
                    $schema = $this->namedSchema($returns->class, $context, 'output');
                    $response['content'] = [$returns->contentType => [
                        'schema' => $returns->list ? ['type' => 'array', 'items' => $schema] : $schema,
                    ]];
                }
                $responses[(string) $returns->status] = $response;
            }

            return $responses;
        }

        $type = $method->getReturnType();
        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();
            if (in_array($name, ['void', 'never', 'null'], true)) {
                return ['204' => ['description' => 'No Content']];
            }
            if ($name === Response::class || is_subclass_of($name, Response::class)) {
                return ['default' => ['description' => 'Not documented: the handler returns a Response. Add #[Returns] to describe it.']];
            }
        }

        $schema = $this->reflectedSchema($type, $docReturn, $context, 'output');
        $responses = ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $schema]]]];
        if ($type !== null && $type->allowsNull() && !($type instanceof ReflectionNamedType && $type->getName() === 'mixed')) {
            $responses['204'] = ['description' => 'No Content'];
        }

        return $responses;
    }

    // --- schemas -------------------------------------------------------------

    /**
     * A schema from a PHP type declaration, refined by a docblock type
     * (`list<User>`) when there is one.
     *
     * @return array<string, mixed>|stdClass
     */
    private function reflectedSchema(?ReflectionType $type, ?string $docType, ReflectionClass $context, string $mode): array|stdClass
    {
        if ($docType !== null && $docType !== '') {
            return $this->docTypeSchema($docType, $context, $mode);
        }
        if ($type === null) {
            return new stdClass();
        }
        if ($type instanceof ReflectionUnionType) {
            $nullable = false;
            $variants = [];
            foreach ($type->getTypes() as $t) {
                if ($t instanceof ReflectionNamedType && $t->getName() === 'null') {
                    $nullable = true;
                    continue;
                }
                $variants[] = $this->reflectedSchema($t, null, $context, $mode);
            }
            $schema = count($variants) === 1 ? $variants[0] : ['anyOf' => $variants];

            return $nullable ? self::nullable($schema) : $schema;
        }
        if (!$type instanceof ReflectionNamedType) {
            return new stdClass(); // intersection types
        }

        $schema = $this->namedSchema($type->getName(), $context, $mode);

        return $type->allowsNull() && !in_array($type->getName(), ['mixed', 'null'], true) ? self::nullable($schema) : $schema;
    }

    /**
     * A schema from a docblock type: scalars, classes, `list<X>`, `array<K, V>`,
     * `X[]`, `?X` and `X|null`.
     *
     * @return array<string, mixed>|stdClass
     */
    private function docTypeSchema(string $type, ReflectionClass $context, string $mode): array|stdClass
    {
        $type = trim($type);
        if (str_starts_with($type, '?')) {
            return self::nullable($this->docTypeSchema(substr($type, 1), $context, $mode));
        }

        $parts = self::splitTopLevel($type, '|');
        if (count($parts) > 1) {
            $nullable = false;
            $variants = [];
            foreach ($parts as $part) {
                if (strtolower($part) === 'null') {
                    $nullable = true;
                } else {
                    $variants[] = $this->docTypeSchema($part, $context, $mode);
                }
            }
            $schema = count($variants) === 1 ? $variants[0] : ['anyOf' => $variants];

            return $nullable ? self::nullable($schema) : $schema;
        }

        if (str_ends_with($type, '[]')) {
            return ['type' => 'array', 'items' => $this->docTypeSchema(substr($type, 0, -2), $context, $mode)];
        }

        if (preg_match('/^([A-Za-z0-9_\\\\-]+)<(.+)>$/s', $type, $m) === 1) {
            $generic = strtolower($m[1]);
            $arguments = self::splitTopLevel($m[2], ',');
            if ($this->resolveClass($m[1], $context) === Page::class) {
                return $this->pageSchema($this->docTypeSchema((string) end($arguments), $context, $mode));
            }
            if (in_array($generic, ['list', 'non-empty-list', 'iterable', 'array', 'non-empty-array'], true)) {
                if (count($arguments) === 2 && !in_array(strtolower($arguments[0]), ['int', 'integer'], true)) {
                    return ['type' => 'object', 'additionalProperties' => $this->docTypeSchema($arguments[1], $context, $mode)];
                }

                return ['type' => 'array', 'items' => $this->docTypeSchema((string) end($arguments), $context, $mode)];
            }
            if ($generic === 'class-string') {
                return ['type' => 'string'];
            }

            return new stdClass();
        }

        return $this->namedSchema($type, $context, $mode);
    }

    /** @return array<string, mixed>|stdClass */
    private function namedSchema(string $name, ReflectionClass $context, string $mode): array|stdClass
    {
        $builtin = match (strtolower($name)) {
            'int', 'integer', 'positive-int', 'negative-int', 'non-negative-int', 'non-positive-int' => ['type' => 'integer'],
            'float', 'double' => ['type' => 'number'],
            'bool', 'boolean', 'true', 'false' => ['type' => 'boolean'],
            'string', 'non-empty-string', 'numeric-string', 'class-string', 'lowercase-string' => ['type' => 'string'],
            'null' => ['type' => 'null'],
            'array', 'iterable', 'object', 'mixed', 'self', 'static' => new stdClass(),
            default => null,
        };
        if ($builtin !== null) {
            return $builtin;
        }

        $class = $this->resolveClass($name, $context);
        if ($class === null) {
            return new stdClass();
        }
        if (is_a($class, DateTimeInterface::class, true)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }
        if (enum_exists($class)) {
            return self::enumSchema($class);
        }

        return $this->classSchema($class, $mode);
    }

    /**
     * A $ref to the component schema of $class, built on first use.
     * Mode "output" (responses): every public property is always present.
     * Mode "input" (#[Body]): a property is required unless its constructor
     * parameter has a default.
     *
     * @param class-string $class
     * @return array{'$ref': string}
     */
    private function classSchema(string $class, string $mode): array
    {
        $id = $class . '|' . $mode;
        if (!isset($this->schemaNames[$id])) {
            $name = $this->componentName($class, $mode);
            $this->schemaNames[$id] = $name;
            $this->schemas[$name] = new stdClass(); // placeholder: self-referencing classes
            $this->schemas[$name] = $this->buildClassSchema(new ReflectionClass($class), $mode);
        }

        return ['$ref' => '#/components/schemas/' . $this->schemaNames[$id]];
    }

    /** @return array<string, mixed> */
    private function buildClassSchema(ReflectionClass $class, string $mode): array
    {
        $schema = ['type' => 'object'];
        $summary = self::doc($class->getDocComment())['summary'];
        if ($summary !== '') {
            $schema['description'] = $summary;
        }
        if ($class->implementsInterface(JsonSerializable::class)) {
            $schema['description'] = trim(($summary !== '' ? $summary . ' ' : '') . 'Shaped by jsonSerialize(); fields not documented.');

            return $schema;
        }

        $constructor = $class->getConstructor();
        $paramDocs = self::paramTypes($constructor?->getDocComment() ?: false);
        $defaults = [];
        foreach ($constructor?->getParameters() ?? [] as $p) {
            $defaults[$p->getName()] = $p->isDefaultValueAvailable();
        }

        $properties = [];
        $required = [];
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $name = $property->getName();
            $json = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));

            $propertyDoc = self::doc($property->getDocComment());
            $docType = $propertyDoc['var'] ?? $paramDocs[$name] ?? null;
            $propertySchema = $this->reflectedSchema($property->getType(), $docType, $class, $mode);
            if ($propertyDoc['summary'] !== '' && is_array($propertySchema) && !isset($propertySchema['$ref'])) {
                $propertySchema['description'] = $propertyDoc['summary'];
            }
            $properties[$json] = $propertySchema;

            if ($mode === 'output' || !($defaults[$name] ?? false)) {
                $required[] = $json;
            }
        }

        $schema['properties'] = $properties === [] ? new stdClass() : $properties;
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /** A unique component name: the short class name where possible. */
    private function componentName(string $class, string $mode): string
    {
        $taken = array_flip($this->schemaNames);
        $segments = explode('\\', $class);
        $short = (string) array_pop($segments);

        // The same class as body and response: two schemas, the second one suffixed.
        $name = match (true) {
            $mode === 'input' && isset($this->schemaNames[$class . '|output']) => $short . 'Input',
            $mode === 'output' && isset($this->schemaNames[$class . '|input']) => $short . 'Output',
            default => $short,
        };
        // Two classes with one short name: prefix namespace segments (Users_User).
        while (isset($taken[$name]) || $name === 'Error') {
            $name = (array_pop($segments) ?? 'X') . '_' . $name;
        }

        return $name;
    }

    /** @param class-string<UnitEnum> $class */
    private static function enumSchema(string $class): array
    {
        $reflection = new ReflectionEnum($class);
        if (!is_subclass_of($class, BackedEnum::class)) {
            return ['type' => 'string', 'enum' => array_map(static fn ($c) => $c->getName(), $reflection->getCases())];
        }

        $values = array_map(static fn (BackedEnum $case) => $case->value, $class::cases());

        return ['type' => (string) $reflection->getBackingType() === 'int' ? 'integer' : 'string', 'enum' => $values];
    }

    /** @return array<string, mixed>|stdClass */
    private static function nullable(array|stdClass $schema): array|stdClass
    {
        if ($schema instanceof stdClass) {
            return $schema; // already anything
        }
        if (isset($schema['type']) && is_string($schema['type']) && !isset($schema['$ref'])) {
            $schema['type'] = $schema['type'] === 'null' ? 'null' : [$schema['type'], 'null'];
            if (isset($schema['enum'])) {
                $schema['enum'][] = null;
            }

            return $schema;
        }
        if (isset($schema['anyOf'])) {
            $schema['anyOf'][] = ['type' => 'null'];

            return $schema;
        }

        return ['anyOf' => [$schema, ['type' => 'null']]];
    }

    // --- fixed parts ---------------------------------------------------------

    private static function errorSchema(): array
    {
        return [
            'type' => 'object',
            'description' => 'Every error response (rendered by the Kernel).',
            'properties' => [
                'error' => ['type' => 'string'],
                'status' => ['type' => 'integer'],
                'errors' => [
                    'type' => 'object',
                    'description' => 'Field => message; only on 422.',
                    'additionalProperties' => ['type' => 'string'],
                ],
            ],
            'required' => ['error', 'status'],
        ];
    }

    private static function errorResponses(): array
    {
        $response = static fn (string $description) => [
            'description' => $description,
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]],
        ];

        return [
            'BadRequest' => $response('A path parameter has the wrong type.'),
            'Unauthorized' => $response('No valid access token.'),
            'Forbidden' => $response('The token lacks the module scope, or a policy denied the caller.'),
            'NotFound' => $response('No such resource.'),
            'ValidationFailed' => $response('Invalid input; `errors` names each field.'),
        ];
    }

    /** @param array<string, string> $scopes */
    private function securityScheme(array $scopes): array
    {
        ksort($scopes);
        $base = $this->server !== null && $this->server !== '' ? rtrim($this->server, '/') : '';

        return [
            'type' => 'oauth2',
            'description' => 'Authorization code with PKCE. Scope = module name; platform modules (login, oauth, org) need none.',
            'flows' => ['authorizationCode' => [
                'authorizationUrl' => $base . '/oauth/authorize',
                'tokenUrl' => $base . '/oauth/token',
                'refreshUrl' => $base . '/oauth/token',
                'scopes' => $scopes === [] ? new stdClass() : $scopes,
            ]],
        ];
    }

    // --- data tables ---------------------------------------------------------

    /**
     * A $ref to "<Item>Page": a {@see Page} whose items have $itemSchema.
     *
     * @param array<string, mixed>|stdClass $itemSchema
     * @return array{'$ref': string}
     */
    private function pageSchema(array|stdClass $itemSchema): array
    {
        $id = 'page|' . json_encode($itemSchema);
        if (!isset($this->schemaNames[$id])) {
            $base = is_array($itemSchema) && isset($itemSchema['$ref'])
                ? substr((string) strrchr((string) $itemSchema['$ref'], '/'), 1) . 'Page'
                : 'Page';
            $name = $base;
            for ($i = 2; isset($this->schemas[$name]); $i++) {
                $name = $base . $i;
            }
            $this->schemaNames[$id] = $name;
            $this->schemas[$name] = [
                'type' => 'object',
                'description' => 'One page of a list.',
                'properties' => [
                    'items' => ['type' => 'array', 'items' => $itemSchema],
                    'page' => ['type' => 'integer', 'minimum' => 1],
                    'per_page' => ['type' => 'integer', 'minimum' => 1],
                    'total' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Matching rows on all pages.'],
                    'total_pages' => ['type' => 'integer', 'minimum' => 0],
                ],
                'required' => ['items', 'page', 'per_page', 'total', 'total_pages'],
            ];
        }

        return ['$ref' => '#/components/schemas/' . $this->schemaNames[$id]];
    }

    private static function dataTable(string $class): DataTable
    {
        if (!is_subclass_of($class, DataTable::class)) {
            throw new LogicException("#[Paginated($class)]: not a DataTable.");
        }

        return new $class();
    }

    /**
     * The query parameters a {@see TableQuery} reads.
     *
     * @return list<array<string, mixed>>
     */
    private static function tableParameters(DataTable $table): array
    {
        $names = static fn (array $columns) => array_map(static fn (Column $c) => $c->name, $columns);
        $code = static fn (array $list) => implode(', ', array_map(static fn ($n) => '`' . $n . '`', $list));

        $parameters = [
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => TableQuery::MAX_PAGE, 'default' => 1]],
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $table->maxPerPage(), 'default' => $table->perPage()]],
        ];

        $sortable = $names($table->sortableColumns());
        if ($sortable !== []) {
            $one = '-?(?:' . implode('|', $sortable) . ')';
            $schema = ['type' => 'string', 'pattern' => '^' . $one . '(?:,' . $one . ')*$'];
            if ($table->defaultSort() !== '') {
                $schema['default'] = $table->defaultSort();
            }
            $parameters[] = [
                'name' => 'sort',
                'in' => 'query',
                'description' => 'Comma-separated columns, `-` for descending: ' . $code($sortable) . '.',
                'schema' => $schema,
            ];
        }

        $searchable = $names($table->searchableColumns());
        if ($searchable !== []) {
            $parameters[] = [
                'name' => 'search',
                'in' => 'query',
                'description' => 'Words; each must be contained in one of ' . $code($searchable) . '.',
                'schema' => ['type' => 'string', 'maxLength' => TableQuery::MAX_SEARCH_LENGTH],
            ];
        }

        $filterable = $table->filterableColumns();
        if ($filterable !== []) {
            $properties = [];
            $lines = [];
            foreach ($filterable as $column) {
                $value = self::columnValueSchema($column);
                $operators = [];
                foreach ($column->operators() as $operator) {
                    $operators[$operator] = match ($operator) {
                        'null' => ['type' => 'boolean'],
                        'in' => ['type' => 'string', 'description' => 'Comma-separated values.'],
                        'contains', 'starts' => ['type' => 'string'],
                        default => $value,
                    };
                }
                $property = ['anyOf' => [$value, ['type' => 'object', 'properties' => $operators, 'additionalProperties' => false]]];
                if ($column->description !== '') {
                    $property = ['description' => $column->description] + $property;
                }
                $properties[$column->name] = $property;
                $lines[] = '- `' . $column->name . '`: ' . implode(', ', $column->operators());
            }
            $parameters[] = [
                'name' => 'filter',
                'in' => 'query',
                'style' => 'deepObject',
                'explode' => true,
                'description' => "`filter[column]=value` (equals) or `filter[column][operator]=value`; all filters must match.\n\n" . implode("\n", $lines),
                'schema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false],
            ];
        }

        return $parameters;
    }

    /** @return array<string, mixed> */
    private static function columnValueSchema(Column $column): array
    {
        return match ($column->type) {
            ColumnType::String => ['type' => 'string'],
            ColumnType::Int => ['type' => 'integer'],
            ColumnType::Float => ['type' => 'number'],
            ColumnType::Bool => ['type' => 'boolean'],
            ColumnType::Date => ['type' => 'string', 'format' => 'date'],
            ColumnType::DateTime => ['type' => 'string', 'description' => 'ISO 8601 date-time, or a date for midnight.'],
            ColumnType::Enum => ['type' => is_int($column->enumValues()[0] ?? '') ? 'integer' : 'string', 'enum' => $column->enumValues()],
        };
    }

    // --- helpers -------------------------------------------------------------

    private function operationId(string $key, string $handler, string $httpMethod): string
    {
        $parts = preg_split('/[^A-Za-z0-9]+/', $key . ' ' . $handler, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $id = lcfirst(implode('', array_map('ucfirst', $parts)));
        if (isset($this->operationIds[$id])) {
            $id .= ucfirst(strtolower($httpMethod));
        }
        $unique = $id;
        for ($i = 2; isset($this->operationIds[$unique]); $i++) {
            $unique = $id . $i;
        }
        $this->operationIds[$unique] = true;

        return $unique;
    }

    private static function policyLabel(Authorize $authorize): string
    {
        if ($authorize->arguments === []) {
            return $authorize->policy;
        }

        return $authorize->policy . '(' . implode(', ', array_map(
            static fn ($a) => is_bool($a) ? ($a ? 'true' : 'false') : (string) $a,
            $authorize->arguments,
        )) . ')';
    }

    private static function statusText(int $status): string
    {
        return match ($status) {
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            204 => 'No Content',
            301, 302, 303, 307, 308 => 'Redirect',
            default => 'Response',
        };
    }

    /**
     * @template T of object
     * @param array<int, \ReflectionAttribute<T>> $attributes
     * @return list<T>
     */
    private static function instances(array $attributes): array
    {
        return array_map(static fn ($a) => $a->newInstance(), $attributes);
    }

    /**
     * Summary (first paragraph), description (the rest) and the @return / @var
     * types of a docblock.
     *
     * @return array{summary: string, description: string, return: ?string, var: ?string}
     */
    private static function doc(string|false $comment): array
    {
        $result = ['summary' => '', 'description' => '', 'return' => null, 'var' => null];
        if ($comment === false || $comment === '') {
            return $result;
        }

        $body = (string) preg_replace(['#^/\*\*#', '#\*/$#'], '', trim($comment));
        $lines = array_map(static fn (string $l) => rtrim((string) preg_replace('/^\s*\*? ?/', '', $l)), explode("\n", $body));

        $text = [];
        foreach ($lines as $line) {
            if (str_starts_with(ltrim($line), '@')) {
                if (preg_match('/^@(return|var)\s+(\S+(?:<[^>]*>)?\S*)/', ltrim($line), $m) === 1) {
                    $result[$m[1]] ??= self::docTypeToken(ltrim($line), $m[1]);
                }
                continue;
            }
            if ($result['return'] === null && $result['var'] === null) {
                $text[] = $line;
            }
        }

        // {@see \Foo\Bar} / {@link Bar::baz()} → Bar / Bar::baz()
        $plain = (string) preg_replace('/\{@(?:see|link)\s+\\\\?(?:[A-Za-z0-9_]+\\\\)*([^\s}]+)[^}]*\}/', '$1', implode("\n", $text));
        $paragraphs = preg_split('/\n\s*\n/', trim($plain)) ?: [];
        $summary = trim((string) preg_replace('/\s+/', ' ', (string) array_shift($paragraphs)));

        // A long first paragraph: its first sentence is the summary, the rest description.
        if (strlen($summary) > 120 && preg_match('/^(.+?[.!?])\s+(.+)$/s', $summary, $m) === 1) {
            $summary = $m[1];
            array_unshift($paragraphs, $m[2]);
        }
        $result['summary'] = $summary;
        $result['description'] = trim(implode("\n\n", $paragraphs));

        return $result;
    }

    /** The full type after "@return"/"@var", generics with spaces included. */
    private static function docTypeToken(string $line, string $tag): string
    {
        $rest = ltrim(substr($line, strlen($tag) + 1));
        $depth = 0;
        $type = '';
        for ($i = 0, $n = strlen($rest); $i < $n; $i++) {
            $c = $rest[$i];
            if ($depth === 0 && ctype_space($c)) {
                break;
            }
            $depth += $c === '<' || $c === '{' ? 1 : ($c === '>' || $c === '}' ? -1 : 0);
            $type .= $c;
        }

        return $type;
    }

    /** @return array<string, string> parameter name => docblock type */
    private static function paramTypes(string|false $comment): array
    {
        $types = [];
        if ($comment === false) {
            return $types;
        }
        $body = (string) preg_replace(['#^/\*\*#', '#\*/$#'], '', trim($comment));
        foreach (explode("\n", $body) as $line) {
            $line = trim((string) preg_replace('/^\s*\*? ?/', '', $line));
            if (str_starts_with($line, '@param ')) {
                $type = self::docTypeToken($line, 'param');
                if (preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)/', substr($line, 7 + strlen($type)), $m) === 1) {
                    $types[$m[1]] = $type;
                }
            }
        }

        return $types;
    }

    /** @return list<string> */
    private static function splitTopLevel(string $type, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        for ($i = 0, $n = strlen($type); $i < $n; $i++) {
            $c = $type[$i];
            $depth += $c === '<' || $c === '{' || $c === '(' ? 1 : ($c === '>' || $c === '}' || $c === ')' ? -1 : 0);
            if ($c === $separator && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
            } else {
                $current .= $c;
            }
        }
        $parts[] = trim($current);

        return array_values(array_filter($parts, 'strlen'));
    }

    /** A docblock class name resolved like PHP would: `use` imports, then the namespace. */
    private function resolveClass(string $name, ReflectionClass $context): ?string
    {
        $exists = static fn (string $c) => class_exists($c) || interface_exists($c) || enum_exists($c);

        if (str_starts_with($name, '\\')) {
            $name = ltrim($name, '\\');

            return $exists($name) ? $name : null;
        }

        [$first, $rest] = array_pad(explode('\\', $name, 2), 2, null);
        $uses = $this->uses((string) $context->getFileName());
        if (isset($uses[strtolower($first)])) {
            $candidate = $uses[strtolower($first)] . ($rest !== null ? '\\' . $rest : '');

            return $exists($candidate) ? $candidate : null;
        }

        $candidate = ($context->getNamespaceName() !== '' ? $context->getNamespaceName() . '\\' : '') . $name;
        if ($exists($candidate)) {
            return $candidate;
        }

        return $exists($name) ? $name : null;
    }

    /** @return array<string, string> lowercased alias => class */
    private function uses(string $file): array
    {
        if (isset($this->uses[$file])) {
            return $this->uses[$file];
        }
        if ($file === '' || !is_file($file)) {
            return $this->uses[$file] = [];
        }

        $tokens = token_get_all((string) file_get_contents($file));
        $uses = [];
        $depth = 0;
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                continue;
            }
            if ($t === '}') {
                $depth--;
                continue;
            }
            if ($depth !== 0 || !is_array($t) || $t[0] !== T_USE) {
                continue;
            }

            // use A\B [as C][, D\E [as F]];  (function/const and group imports skipped)
            $name = null;
            $skip = false;
            for ($i++; $i < $n && $tokens[$i] !== ';'; $i++) {
                $u = $tokens[$i];
                if ($u === '{' || (is_array($u) && in_array($u[0], [T_FUNCTION, T_CONST], true))) {
                    $skip = true;
                }
                if ($skip) {
                    continue;
                }
                if (is_array($u) && in_array($u[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)) {
                    if ($name !== null && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][0] === T_AS) {
                        $uses[strtolower($u[1])] = $name;
                        $name = null;
                    } else {
                        $name = ltrim($u[1], '\\');
                        $parts = explode('\\', $name);
                        $uses[strtolower((string) end($parts))] = $name;
                    }
                } elseif ($u === ',') {
                    $name = null;
                }
            }
        }

        return $this->uses[$file] = $uses;
    }
}
