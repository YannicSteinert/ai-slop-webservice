# OpenAPI

[`docs/openapi/`](openapi/) describes every route of the code base as
OpenAPI 3.1. It is **generated from the code**, never edited by hand:

```
docs/openapi/
  api.json              every module (reference, Swagger UI)
  platform.json         login, oauth, org: for the shared sign-in package
  users.json            one app module with all its submodules, nothing else:
  usermanagement.json   for that module's front-end
```

A front-end generates its types from its module's file; sign-in, token refresh
and `/org/me` come from `platform.json` through the shared package, once. Each
module file still carries the OAuth2 security scheme (authorize/token URLs and
the module's scope), so Swagger UI can sign in from it alone.

```
php bin/console openapi:generate            # (re)write every file (composer openapi)
php bin/console openapi:generate --check    # exit 1 if any is out of date (part of composer check)
```

Commit the regenerated files together with the route change, so API changes
show up in review as a diff. `composer check` (what CI runs) fails when you
forget. The folder belongs to the generator: a file of a module that no longer
exists fails `--check`, and the next run deletes it.

Options:

| Option | Effect |
|---|---|
| `--module=<name>` | Only that module's file (`--module=platform` for `platform.json`) |
| `--out=<file>` | With `--module`: write it somewhere else |
| `--server=<url>` | Add a `servers` entry and make the OAuth URLs absolute (for Swagger UI); use it with `--out`, or `--check` will see the committed files as stale |
| `--title=…`, `--api-version=…` | The `info` block |

A React app generates its TypeScript types from its module's file, for example
`npx openapi-typescript ../webservice/docs/openapi/usermanagement.json -o src/api/schema.d.ts`.

## In development: Swagger UI at /openapi

With config `openapi.serve` on, the API serves Swagger UI at `/openapi` and the
documents at `/openapi/<name>` (`api`, `platform`, a module; no `.json`, which
`php -S` would treat as a missing file). They are generated per request from the
routes of this deployment, with its URL as server, so they're always current.

"Authorize" is the real sign-in (authorization code + PKCE, dev login
`devuser` / `secret`) as a public client, so tokens carry real scopes and roles.
Once per machine:

```
php bin/console openapi:client http://127.0.0.1:8080   # the URL in the address bar
```

and put the printed id into `config/config.local.php`:
`'openapi' => ['serve' => true, 'client_id' => '…']`. A module added later needs
`php bin/console oauth:client:scopes <client_id> users,<new>`.

Swagger UI comes from a pinned jsdelivr build with SRI (nothing in `vendor/`).
The mount ([`DocsWebservice`](../src/OpenApi/DocsWebservice.php)) is added by
`Application`, not `config/modules.php`. `config:check` reports `openapi.serve`
as an error: development only.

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
| `#[Paginated(XTable::class)]` | query parameters `page`, `per_page`, `sort`, `search`, `filter` (deepObject) from the table definition, plus 422 |
| `@return Page<X>` | the response `XPage` (`items`, `page`, `per_page`, `total`, `total_pages`) |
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
