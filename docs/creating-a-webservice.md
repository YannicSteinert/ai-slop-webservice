# Creating a Webservice (a Module)

This is the core workflow. We'll build a complete **`products`** module: routes,
a repository, a migration, and a test. Every module follows this same shape.

A module is a directory under `src/Modules/<Name>/` containing:

```
src/Modules/Products/
    ProductsWebservice.php          the API (routes)
    ProductsRepository.php          data access (optional)
    Migrations/                     this module's schema (optional)
        M0001_CreateProductsTable.php
```

## Step 1 — Write the webservice class

Create `src/Modules/Products/ProductsWebservice.php`. Extend
[`bapersbw\Webservice`](../src/Webservice.php) and declare routes with the
`#[Route]` attribute. Paths are **relative to the module**: the `/products`
prefix comes from the module map (step 3).

```php
<?php

declare(strict_types=1);

namespace bapersbw\Modules\Products;

use bapersbw\Attributes\Route;
use bapersbw\Exceptions\HttpException;
use bapersbw\Http\Response;
use bapersbw\Webservice;

final class ProductsWebservice extends Webservice
{
    #[Route('GET', '/')]                       // GET /products
    public function index(): Response
    {
        return $this->ok(['products' => []]);
    }

    #[Route('GET', '/{id}')]                    // GET /products/42
    public function show(int $id): Response
    {
        return $this->ok(['id' => $id]);
    }

    #[Route('POST', '/')]                       // POST /products
    public function store(): Response
    {
        // Validate every input on the server (BSI CON.10.A8).
        $name = $this->request->input('name');
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 200) {
            throw new HttpException(422, 'name must be 1–200 characters.');
        }

        return $this->created(['id' => 1, 'name' => trim($name)]);
    }
}
```

Things to notice:

- **Every route needs a bearer token by default.** Routes are deny-by-default
  (BSI CON.10.A2): without `#[Authorize]`, the caller must still be
  authenticated. Add `#[AllowAnonymous]` only for routes that really must be
  public. See [Authorization](authorization.md).
- **`$this->request`** is the current [`Request`](routing.md#the-request-object),
  available because the Kernel calls `withContext()` before invoking the handler.
- **Response helpers** come from the base class: `ok($data)` (200),
  `created($data)` (201), `json($data, $status)`, `noContent()` (204),
  `redirect($location)`. Returning a plain array/value also becomes JSON; see
  [Routing → return values](routing.md#what-a-handler-may-return).
- **`{id}` becomes the `$id` argument**, validated against the declared type:
  `/products/abc` is a 400, not product 0. See [Routing](routing.md).
- **Body fields arrive unchecked.** Validate them in the handler, as `store()`
  does. Error messages must not reveal internals (BSI CON.10.A10).

## Step 2 — (optional) Add a repository for data access

If the module talks to the database, give it a repository extending
[`Repository`](../src/Database/Repository.php). Create
`src/Modules/Products/ProductsRepository.php`:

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
}
```

You now have `find()`, `all()`, `where()`, `create()`, `update()` and `delete()`
for free. Values are always bound as SQL parameters, and column names must be
plain identifiers (see [Database & Repositories](database.md)). Still pick the
fields you accept rather than passing `$this->request->body` straight in.

### How dependencies reach your webservice

Declare them in the constructor; they are **autowired**. The repository only
needs a `Connection`, which the container knows how to build, so this just
works:

```php
final class ProductsWebservice extends Webservice
{
    public function __construct(
        private readonly ProductsRepository $products,
    ) {
    }

    #[Route('GET', '/')]
    public function index(): Response
    {
        return $this->ok(['products' => $this->products->all()]);
    }

    #[Route('GET', '/{id}')]
    public function show(int $id): Response
    {
        $product = $this->products->find($id);
        if ($product === null) {
            throw new HttpException(404, 'Product not found.');
        }

        return $this->ok($product);
    }
}
```

The Kernel resolves the webservice via the container, which inspects the
constructor, sees `ProductsRepository`, builds it, sees *it* needs a
`Connection`, and supplies the one bound in `Application`. You can inject any
autowireable service this way (`TokenStore`, `RateLimiter`,
`Psr\Log\LoggerInterface`, `bapersbw\Logging\SecurityLogger`, another
repository, …). See [Architecture → container](architecture.md#the-dependency-container).

## Step 3 — Register the module

Add one line to [`config/modules.php`](../config/modules.php):

```php
use bapersbw\Modules\Products\ProductsWebservice;

return [
    'users'    => UsersWebservice::class,
    'login'    => LoginWebservice::class,
    'oauth'    => OAuthWebservice::class,
    'products' => ProductsWebservice::class,   // ← GET/POST /products/...
];
```

The key is the first URL segment. That's the entire registration: the router
discovers the routes from the class's attributes.

## Step 4 — (optional) Add a migration

Put schema changes in the module's `Migrations/` folder; the console discovers
and runs them, and so does the test client (against in-memory sqlite). Write
the DDL for both drivers. Create
`src/Modules/Products/Migrations/M0001_CreateProductsTable.php`:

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
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            default => 'CREATE TABLE products (
                id INT IDENTITY(1,1) PRIMARY KEY,
                name NVARCHAR(200) NOT NULL,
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

Then:

```bash
php bin/console migrate
```

Name classes with a sortable prefix (`M0001_`, `M0002_`, …); they run in that
order, each in its own transaction. See [Migrations](migrations.md).

## Step 5 — Test it

Use the [`TestClient`](../src/Testing/TestClient.php). `actingAs()` issues a
real bearer token, because the API accepts nothing else:

```php
// tests/products_test.php
<?php

use bapersbw\Auth\Identity;

test('GET /products needs a token', function (): void {
    client()->get('/products')->assertStatus(401);
});

test('GET /products returns a list', function (): void {
    client()->actingAs(new Identity('alice'))
        ->get('/products')->assertOk()->assertJsonContains(['products' => []]);
});

test('POST /products validates the name', function (): void {
    client()->actingAs(new Identity('alice'))
        ->post('/products', ['name' => ''])->assertStatus(422);
});
```

Run `php tests/run.php`. See [Testing](testing.md) for more.

## Checklist for a new module

- [ ] `src/Modules/<Name>/<Name>Webservice.php` extends `Webservice`, methods carry `#[Route]`
- [ ] every input validated in the handler; public routes marked `#[AllowAnonymous]`
- [ ] (optional) `<Name>Repository.php` extends `Repository`
- [ ] (optional) `Migrations/M####_*.php` implement `Migration`, for sqlite and MSSQL
- [ ] one line in `config/modules.php`
- [ ] a `tests/<name>_test.php`

No other file needs to change. That isolation is the point: a module is a
self-contained slice of the system.

## Securing routes

Any token is enough by default. To require a type or a role, add `#[Authorize]`:

```php
#[Authorize('authenticated', 'user', 'admin')]   // human with the admin role
#[Route('POST', '/')]
public function store(): Response { /* ... */ }
```

For objects addressed by id, also check that the caller may access *that*
object, with a policy of your own. Full details in
[Authorization & Policies](authorization.md).
