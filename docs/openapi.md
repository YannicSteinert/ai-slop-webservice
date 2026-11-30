# OpenAPI

[`docs/openapi.json`](openapi.json) describes every route of the code base as
OpenAPI 3.1. It is **generated from the code**, never edited by hand:

```
php bin/console openapi:generate            # (re)write docs/openapi.json
php bin/console openapi:generate --check    # exit 1 if it is out of date (part of composer check)
```

Commit the regenerated file together with the route change, so API changes
show up in review as a diff. `composer check` (what CI runs) fails when you forget.

Options:

| Option | Effect |
|---|---|
| `--module=<name>` | One app module plus the platform (what one front-end uses), written to `docs/openapi/<name>.json` |
| `--out=<file>` | Write somewhere else |
| `--server=<url>` | Add a `servers` entry and make the OAuth URLs absolute (for Swagger UI) |
| `--title=…`, `--api-version=…` | The `info` block |

React apps can generate TypeScript types from it, for example
`npx openapi-typescript docs/openapi/<module>.json -o src/api/schema.d.ts`.

## What is read from the code

The generator ([`OpenApiGenerator`](../src/OpenApi/OpenApiGenerator.php)) uses
the same sources as the router, so the document can't describe routes that
don't exist:

| In the code | In the document |
|---|---|
| `config/modules.php` key + `#[Route]` path | the path (`/usermanagement/roles/{id}`) |
| `{id:\d+}` and the handler's `int $id` | path parameter, typed; a string constraint becomes `pattern` |
| no `#[AllowAnonymous]` | OAuth2 with the module's scope (platform modules: no scope), plus 401/403 |
| `#[Authorize(...)]` | listed in the description and as `x-authorize` |
| the return type, or `@return list<X>` for arrays | the 200 response |
| a nullable return type | also 204 |
| `void` | 204 |
| the method docblock | summary (first paragraph or sentence) and description |
| path parameters | 404; typed ones also 400 |

Response classes become schemas the way
[`Response::json()`](../src/Http/Response.php) serialises them: public
properties, snake_case keys, `DateTimeImmutable` as `date-time` strings, backed
enums by value, nested classes as `$ref`. Array properties need a type in a
docblock to describe their items:

```php
final readonly class RoleListItem
{
    /** @param list<PermissionRef> $permissions */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $clientId,
        public array $permissions,
    ) {}
}
```

## What you add by hand

The generator can't see what a handler reads from `$this->request` or what is
inside a `Response` it builds. Two attributes say it:

```php
#[Body(CreateRoleInput::class)]          // request body; adds 422
#[Returns(Role::class, 201)]             // the response: class, status
#[Route('POST', '/')]
public function store(): Response { ... return $this->created($role); }
```

- [`#[Body]`](../src/Attributes/Body.php) names a readonly class describing the
  input. A field is required unless its constructor parameter has a default.
  It's documentation only: nothing is validated or bound at runtime.
- [`#[Returns]`](../src/Attributes/Returns.php) is repeatable;
  `#[Returns(X::class, list: true)]` is a JSON array, `#[Returns(null, 204)]` no body.

A handler that returns `Response` without `#[Returns]` is documented as
*"Not documented"*. That's the case for the login and OAuth endpoints, which
answer with redirects, HTML and OAuth-specific JSON.
