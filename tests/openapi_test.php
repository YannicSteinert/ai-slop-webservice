<?php

declare(strict_types=1);

use bapersbw\Attributes\AllowAnonymous;
use bapersbw\Attributes\Authorize;
use bapersbw\Attributes\Body;
use bapersbw\Attributes\Returns;
use bapersbw\Attributes\Route;
use bapersbw\Http\Response;
use bapersbw\Modules\Login\LoginWebservice;
use bapersbw\OpenApi\OpenApiGenerator;
use bapersbw\Webservice;

/** Test-only classes, so the generator is tested apart from the real modules. */
enum OpenApiFixtureStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}

final readonly class OpenApiFixtureTag
{
    public function __construct(public string $label)
    {
    }
}

/** An item. */
final readonly class OpenApiFixtureItem
{
    /** @param list<OpenApiFixtureTag> $tags */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $note,
        public DateTimeImmutable $createdAt,
        public OpenApiFixtureStatus $status,
        public array $tags,
        public ?OpenApiFixtureTag $main = null,
    ) {
    }
}

final readonly class OpenApiFixtureInput
{
    public function __construct(
        public string $name,
        public ?string $note = null,
    ) {
    }
}

final class OpenApiFixtureWebservice extends Webservice
{
    /**
     * List items.
     *
     * Sorted by name.
     *
     * @return list<OpenApiFixtureItem>
     */
    #[Route('GET', '/')]
    public function index(): array
    {
        return [];
    }

    #[Authorize('fixture.view', 'self')]
    #[Route('GET', '/{id:\d+}')]
    public function show(int $id): OpenApiFixtureItem
    {
        throw new LogicException('not called');
    }

    #[Route('GET', '/code/{code:[A-Z]{2}}')]
    public function code(string $code): ?OpenApiFixtureItem
    {
        return null;
    }

    #[Body(OpenApiFixtureInput::class)]
    #[Returns(OpenApiFixtureItem::class, 201)]
    #[Route('POST', '/')]
    public function store(): Response
    {
        return new Response('', 201);
    }

    #[AllowAnonymous]
    #[Route('GET', '/ping')]
    public function ping(): void
    {
    }

    #[Route('GET', '/raw')]
    public function raw(): Response
    {
        return new Response('');
    }
}

final class OpenApiFixtureSubWebservice extends Webservice
{
    #[Route('GET', '/{id:\d+}')]
    public function show(int $id): OpenApiFixtureTag
    {
        return new OpenApiFixtureTag('x');
    }
}

function openapi_fixture(): array
{
    return (new OpenApiGenerator())->generate([
        'login' => LoginWebservice::class,
        'fixture' => OpenApiFixtureWebservice::class,
        'fixture/sub' => OpenApiFixtureSubWebservice::class,
    ]);
}

test('openapi: paths come from the module map and #[Route], submodules included', function (): void {
    $paths = openapi_fixture()['paths'];

    foreach (['/fixture', '/fixture/{id}', '/fixture/code/{code}', '/fixture/ping', '/fixture/sub/{id}', '/login/whoami'] as $path) {
        assert_true(isset($paths[$path]), "missing path {$path}");
    }
    assert_same(['get', 'post'], array_keys($paths['/fixture']));
    assert_same('fixtureSubShow', $paths['/fixture/sub/{id}']['get']['operationId']);
});

test('openapi: path parameters are typed from the handler; string constraints become patterns', function (): void {
    $paths = openapi_fixture()['paths'];

    assert_same(
        [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
        $paths['/fixture/{id}']['get']['parameters'],
    );
    assert_same(['type' => 'string', 'pattern' => '^[A-Z]{2}$'], $paths['/fixture/code/{code}']['get']['parameters'][0]['schema']);
    assert_true(isset($paths['/fixture/{id}']['get']['responses']['400']), 'int parameter can be a 400');
    assert_true(isset($paths['/fixture/{id}']['get']['responses']['404']));
});

test('openapi: security is the module scope; anonymous and platform routes need none', function (): void {
    $paths = openapi_fixture()['paths'];

    assert_same([['oauth2' => ['fixture']]], $paths['/fixture']['get']['security']);
    assert_same([['oauth2' => ['fixture']]], $paths['/fixture/sub/{id}']['get']['security']); // a submodule: its module's scope
    assert_same(2, count($paths['/fixture/ping']['get']['security']));                      // {} = no auth needed
    assert_true(!isset($paths['/fixture/ping']['get']['responses']['401']));
    assert_same(['fixture'], array_keys((array) openapi_fixture()['components']['securitySchemes']['oauth2']['flows']['authorizationCode']['scopes']));
});

test('openapi: docblocks and #[Authorize] describe the operation', function (): void {
    $paths = openapi_fixture()['paths'];

    assert_same('List items.', $paths['/fixture']['get']['summary']);
    assert_same('Sorted by name.', $paths['/fixture']['get']['description']);
    assert_same('Authorization: `fixture.view(self)`', $paths['/fixture/{id}']['get']['description']);
    assert_same([['policy' => 'fixture.view', 'arguments' => ['self']]], $paths['/fixture/{id}']['get']['x-authorize']);
});

test('openapi: responses come from the return type, @return and #[Returns]', function (): void {
    $paths = openapi_fixture()['paths'];
    $json = static fn (array $response) => $response['content']['application/json']['schema'];

    assert_same(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OpenApiFixtureItem']], $json($paths['/fixture']['get']['responses']['200']));
    assert_same(['$ref' => '#/components/schemas/OpenApiFixtureItem'], $json($paths['/fixture/{id}']['get']['responses']['200']));
    assert_true(isset($paths['/fixture/code/{code}']['get']['responses']['204']), 'a nullable return can be empty');
    assert_same([204], array_keys($paths['/fixture/ping']['get']['responses'])); // (PHP makes "204" an int key)
    assert_same(['$ref' => '#/components/schemas/OpenApiFixtureItem'], $json($paths['/fixture']['post']['responses']['201']));
    assert_true(isset($paths['/fixture/raw']['get']['responses']['default']), 'an undocumented Response is flagged');
});

test('openapi: #[Body] is the request body; defaults make a field optional', function (): void {
    $document = openapi_fixture();
    $post = $document['paths']['/fixture']['post'];

    assert_same(['$ref' => '#/components/schemas/OpenApiFixtureInput'], $post['requestBody']['content']['application/json']['schema']);
    assert_true(isset($post['responses']['422']));
    assert_same(['name'], $document['components']['schemas']['OpenApiFixtureInput']['required']);
});

test('openapi: schemas match how Response::json() serialises', function (): void {
    $schema = openapi_fixture()['components']['schemas']['OpenApiFixtureItem'];
    $properties = $schema['properties'];

    assert_same('An item.', $schema['description']);
    assert_same(['id', 'name', 'note', 'created_at', 'status', 'tags', 'main'], $schema['required']); // always present in output
    assert_same(['type' => ['string', 'null']], $properties['note']);
    assert_same(['type' => 'string', 'format' => 'date-time'], $properties['created_at']);
    assert_same(['type' => 'string', 'enum' => ['open', 'closed']], $properties['status']);
    assert_same(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OpenApiFixtureTag']], $properties['tags']);
    assert_same(['anyOf' => [['$ref' => '#/components/schemas/OpenApiFixtureTag'], ['type' => 'null']]], $properties['main']);
});

test('openapi: the output is stable JSON', function (): void {
    $json = OpenApiGenerator::toJson(openapi_fixture());

    assert_same($json, OpenApiGenerator::toJson(openapi_fixture()));
    assert_true(str_ends_with($json, "}\n"));
    json_decode($json, flags: JSON_THROW_ON_ERROR);
});
