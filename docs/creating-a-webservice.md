# Creating a Webservice (a Module)

This is the core workflow. We'll build a complete **`products`** module: an
entity, a repository, a policy, routes with validation, a migration and tests.
Every module follows this same shape. The [`users`](../src/Modules/Users/)
module is the reference implementation; when in doubt, copy it.

## Platform and app modules

```
            ┌──────────────── platform (always mounted, no scope needed) ─────────────────┐
            │  login: sign-in at the IdP   oauth: tokens   org: the user's posting + roles  │
            └───────────────────────────────▲──────────────────────────────────────────────┘
                                            │ Identity (who, roles) on every request
     ┌──────────────────┬───────────────────┴───┬──────────────────────┐
  onboarding/        documents/             products/      …   one app module per front-end:
  (React app A)      (React app B)          (React app C)        a complete API for that app
```

- An **app module** is the complete API for one front-end: everything that app
  needs except who the user is and what they may do. That comes from the
  platform, as the `Identity` with its current roles, and as policies.
- **No auth code in app modules.** They never look up users, check passwords or
  read the org tree; they ask "is there an identity, does it have role X" via
  `#[Authorize]` and policies.
- **An app module stands on its own.** It may use the framework core (`src/`
  outside `Modules/`) but never another module's classes or tables. Then it
  can be deployed alone (platform + it,
  [Deployment → deployment models](deployment.md#deployment-models)) and moved,
  rewritten or retired without touching the others. `tests/standalone_test.php`
  enforces this for every registered module: it boots each one with only the
  platform, and fails if any module refers to another module's classes.
- Data two apps both need belongs in one of them, exposed through its API to
  that app only, or, if it is about people and organisation, in the platform.

## The shape of a module

A module is a directory under `src/Modules/<Name>/`. Each class has **one job**:

```
src/Modules/Products/
    ProductsWebservice.php        HTTP only: routes, read + validate input, respond
    ProductsRepository.php        SQL only: queries, returns Product entities
    Product.php                   data only: a readonly entity (one table row)
    Policies/
        EditProductPolicy.php     who may do what (registered by the webservice)
    Migrations/
        M0001_CreateProductsTable.php
tests/products_test.php
```

Why so strict? A base model that loads itself, validates itself, saves
itself and turns itself into JSON grows into a class nobody dares to touch.
Keeping SQL, data, rules and HTTP apart means each file stays small, two
developers rarely edit the same file, and a reviewer knows where to look.

| Put this… | …here | Never here |
|---|---|---|
| SQL | Repository | Webservice, Policy, Entity |
| "is the caller allowed?" | Policy (`#[Authorize]`) | `if` in the handler |
| "is the input valid?" | Webservice (or a module service once it grows) | Repository |
| fields of a row | Entity | arrays passed around |
| business logic spanning several repositories | `<Name>Service.php` in the module | Webservice |

## Step 1 — The entity

A plain `final readonly class`. Its constructor parameters are its fields. No
methods that touch the database.

```php
<?php

declare(strict_types=1);

namespace bapersbw\Modules\Products;

use DateTimeImmutable;

final readonly class Product
{
    public function __construct(
        public int $id,
        public string $name,
        public string $ownerId,              // column owner_id
        public DateTimeImmutable $createdAt, // column created_at
    ) {
    }
}
```

Columns map to fields by name, `snake_case` → `camelCase`; values are cast to
the declared type (int, float, bool, string, `DateTimeImmutable`, backed
enums). A missing column is an error, not a half-filled object. Returned from
a handler, the entity becomes JSON with **snake_case** keys and ISO 8601 dates:
`{"id": 1, "name": "Gear", "owner_id": "alice", "created_at": "2026-10-18T09:30:00+00:00"}`.
See [Database → entities](database.md#entities).

## Step 2 — The repository

All of the module's SQL, handing out entities:

```php
<?php

declare(strict_types=1);

namespace bapersbw\Modules\Products;

use bapersbw\Database\Repository;

final class ProductsRepository extends Repository
{
    protected function table(): string
    {
        return 'products';
    }

    public function get(int $id): ?Product
    {
        return $this->one(Product::class, $this->find($id));
    }

    /** @return list<Product> */
    public function forOwner(string $ownerId): array
    {
        return $this->many(Product::class, $this->where(['owner_id' => $ownerId]));
    }

    public function add(string $name, string $ownerId): Product
    {
        $id = $this->create(['name' => $name, 'owner_id' => $ownerId]);

        return $this->get((int) $id) ?? throw new \RuntimeException('Inserted product not found.');
    }
}
```

The base class gives you `find()`, `all()`, `where()`, `create()`, `update()`
and `delete()` (rows as arrays), plus `one()`/`many()` to turn rows into
entities. Values are always bound as SQL parameters; column names must be plain
identifiers. Write anything more complex with `$this->db->select(...)` and
**always bind values with `?`**.

## Step 3 — A policy (who may do what)

Roles alone are often not enough: "may edit products" is a role, "may edit
*this* product" needs the object. Policies get the matched route, so they can
look at the `{id}`:

```php
<?php

declare(strict_types=1);

namespace bapersbw\Modules\Products\Policies;

use bapersbw\Auth\Identity;
use bapersbw\Http\Request;
use bapersbw\Modules\Products\ProductsRepository;
use bapersbw\Policy\PolicyInterface;

/** products.edit: the owner, or anyone holding products.admin via their posting. */
final class EditProductPolicy implements PolicyInterface
{
    public function __construct(private readonly ProductsRepository $products)
    {
    }

    public function authorize(Request $request, array $arguments): bool
    {
        $identity = $request->attribute('identity');
        if (!$identity instanceof Identity) {
            return false;
        }
        if ($identity->hasRole('products.admin')) {
            return true;
        }

        $id = $request->attribute('route')->parameters['id'] ?? null;

        return $id !== null && $this->products->get((int) $id)?->ownerId === $identity->id;
    }
}
```

Policies are autowired (here: the repository). See
[Authorization & Policies](authorization.md).

## Step 4 — The webservice

Extend [`Webservice`](../src/Webservice.php), declare routes with `#[Route]`,
and register the module's policies by implementing `ProvidesPolicies`:

```php
<?php

declare(strict_types=1);

namespace bapersbw\Modules\Products;

use bapersbw\Attributes\Authorize;
use bapersbw\Attributes\Route;
use bapersbw\Auth\Identity;
use bapersbw\Exceptions\HttpException;
use bapersbw\Exceptions\ValidationException;
use bapersbw\Http\Response;
use bapersbw\Modules\Products\Policies\EditProductPolicy;
use bapersbw\Policy\ProvidesPolicies;
use bapersbw\Webservice;

final class ProductsWebservice extends Webservice implements ProvidesPolicies
{
    public function __construct(
        private readonly ProductsRepository $products,
    ) {
    }

    public static function policies(): array
    {
        return ['products.edit' => EditProductPolicy::class];
    }

    /** @return list<Product> */
    #[Route('GET', '/mine')]                                    // GET /products/mine
    public function mine(Identity $identity): array
    {
        return $this->products->forOwner($identity->id);
    }

    #[Route('GET', '/{id:\d+}')]                                // GET /products/42
    public function show(int $id): Product
    {
        return $this->products->get($id) ?? throw new HttpException(404, 'Product not found.');
    }

    #[Authorize('authenticated', 'user', 'products.create')]   // role from the org tree
    #[Route('POST', '/')]                                       // POST /products
    public function store(Identity $identity): Response
    {
        $name = trim((string) $this->request->input('name', ''));

        $errors = [];
        if (preg_match('/^.{1,200}$/Du', $name) !== 1) {
            $errors['name'] = 'Required, at most 200 characters.';
        }
        ValidationException::throwIf($errors);              // → 422 with per-field errors

        return $this->created($this->products->add($name, $identity->id));
    }

    #[Authorize('products.edit')]
    #[Route('DELETE', '/{id:\d+}')]
    public function destroy(int $id): Response
    {
        $this->products->delete($id);

        return $this->noContent();
    }
}
```

Things to notice:

- **Every route needs a bearer token by default** (deny-by-default, BSI
  CON.10.A2). `#[AllowAnonymous]` opts out; use it only when a route really
  must be public.
- **`Identity $identity`** in a handler's signature gives you the caller.
  `$this->identity()` does the same.
- **`{id}` becomes `$id`**, validated against the declared type: `/products/abc`
  is a 400, never product 0. `{id:\d+}` additionally keeps it from matching
  `/products/mine`.
- **Return an entity, a list of entities, an array, a `Response`, or `null`**
  (→ 204). See [Routing → return values](routing.md#what-a-handler-may-return).
- **Validate every body field** on the server, even if the React form already
  did. `ValidationException` gives every front-end the same error format:
  `{"error": "Validation failed.", "status": 422, "errors": {"name": "…"}}`.
- **Error messages must not reveal internals** (BSI CON.10.A10): no SQL, no
  stack traces, no "user exists but password wrong".

Dependencies are **autowired**: declare them in the constructor (repositories,
`TokenStore`, `Psr\Log\LoggerInterface`, `bapersbw\Logging\SecurityLogger`,
another module's repository, …). See
[Architecture → container](architecture.md#the-dependency-container).

## Step 5 — Register the module

Add one line to [`config/modules.php`](../config/modules.php). The key is the
first URL segment:

```php
'products' => ProductsWebservice::class,   // ← /products/...
```

That's the entire registration. The routes come from the attributes, the
policies from `policies()`, the migrations from `Migrations/`.

## Step 6 — The migration

Put schema changes in the module's `Migrations/` folder; the console discovers
them, and so does the test client (against in-memory sqlite). Write the DDL for
both drivers:

```php
<?php

declare(strict_types=1);

namespace bapersbw\Modules\Products\Migrations;

use bapersbw\Database\Connection;
use bapersbw\Database\Migration;

final class M0001_CreateProductsTable implements Migration
{
    public function up(Connection $db): void
    {
        $db->execute(match ($db->driver()) {
            'sqlite' => 'CREATE TABLE products (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                owner_id TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            default => 'CREATE TABLE products (
                id INT IDENTITY(1,1) PRIMARY KEY,
                name NVARCHAR(200) NOT NULL,
                owner_id NVARCHAR(100) NOT NULL,
                created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
            )',
        });
    }

    public function down(Connection $db): void
    {
        $db->execute(match ($db->driver()) {
            'sqlite' => 'DROP TABLE IF EXISTS products',
            default => "IF OBJECT_ID('products', 'U') IS NOT NULL DROP TABLE products",
        });
    }
}
```

```bash
php bin/console migrate
```

Numbering (`M0001_`, `M0002_`, …) is **per module**, so two developers working
in different modules never collide. A migration that has been merged is never
edited again; change the schema with a new one. See [Migrations](migrations.md).

## Step 7 — Test it

```php
<?php
// tests/products_test.php

declare(strict_types=1);

use bapersbw\Auth\Identity;
use bapersbw\Modules\Products\ProductsRepository;

test('POST /products needs the products.create role', function (): void {
    client()->actingAs(new Identity('alice'))->post('/products', ['name' => 'Gear'])->assertStatus(403);
});

test('POST /products validates the name', function (): void {
    client()->actingAs(new Identity('alice', roles: ['products.create']))
        ->post('/products', ['name' => ''])
        ->assertStatus(422)
        ->assertJsonContains(['errors' => ['name' => 'Required, at most 200 characters.']]);
});

test('only the owner may delete a product', function (): void {
    $client = client();
    $client->app()->container->get(ProductsRepository::class)->add('Gear', 'alice');

    $client->actingAs(new Identity('bob'))->delete('/products/1')->assertStatus(403);
    $client->actingAs(new Identity('alice'))->delete('/products/1')->assertStatus(204);
});
```

`actingAs()` issues a real bearer token for the identity, and its roles are kept
as given (the test config uses `roles.source = provider`). Run `composer test`.
See [Testing](testing.md).

## Checklist for a new module

- [ ] `<Name>Webservice.php`: HTTP only; every route has `#[Route]`; public routes are `#[AllowAnonymous]`, and they are rare
- [ ] every body field validated; errors through `ValidationException`
- [ ] `<Name>.php` entity (`final readonly`), `<Name>Repository.php` with all the SQL
- [ ] object-level checks in `Policies/`, registered via `ProvidesPolicies`, named `<module>.<rule>`
- [ ] `Migrations/M####_*.php` for sqlite and MSSQL
- [ ] one line in `config/modules.php` (under the app modules)
- [ ] no `use bapersbw\Modules\<Other>\…` anywhere in the module, no other module's tables in its SQL
- [ ] `tests/<name>_test.php`: at least 401/403, validation, and the happy path;
      `TestClient::forModule('<name>')` boots it exactly as a standalone deployment would
- [ ] the front-end's OAuth client gets the scope `<name>`
- [ ] routes that take a body or return a `Response` carry `#[Body]` / `#[Returns]`,
      and `php bin/console openapi:generate` is run ([OpenAPI](openapi.md))
- [ ] `composer check` passes

No other file needs to change. That isolation is the point: a module is a
self-contained slice of the system that one developer can own.
