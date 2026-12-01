# Database & Repositories

Data access has two pieces: a thin connection wrapper and a repository base
class. There is no ORM — repositories return plain arrays.

## `Connection`

[`Connection`](../src/Database/Connection.php) wraps a PDO handle. It connects
**lazily** (nothing happens until the first query) and exposes a small surface:

| Method | Purpose |
|---|---|
| `select($sql, $params = [])` | all rows (`list<array>`) |
| `selectOne($sql, $params = [])` | first row or `null` |
| `execute($sql, $params = [])` | a write; returns affected row count |
| `insert($sql, $params = [])` | a write; returns the generated id |
| `transaction($callback)` | run a closure in a transaction (commit/rollback) |
| `pdo()` | the underlying `PDO` for anything advanced |
| `driver()` | the driver name (`sqlsrv`, `sqlite`, …) |

All queries use prepared statements — **always pass values as `$params`**, never
interpolate them into SQL.

```php
$rows = $db->select('SELECT * FROM products WHERE qty > ?', [10]);
$one  = $db->selectOne('SELECT * FROM products WHERE id = ?', [$id]);
$db->execute('UPDATE products SET qty = ? WHERE id = ?', [5, $id]);

$db->transaction(function (Connection $db) use ($id) {
    $db->execute('UPDATE accounts SET balance = balance - 1 WHERE id = ?', [$id]);
    $db->execute('INSERT INTO ledger (account_id, delta) VALUES (?, ?)', [$id, -1]);
});
```

### Configuration

[`config/config.php`](../config/config.php) → `database`. The production target
is **MSSQL** (`sqlsrv`, needs `ext-pdo_sqlsrv`):

```php
'database' => [
    'driver'   => 'sqlsrv',
    'host'     => 'localhost',
    'port'     => 1433,
    'database' => 'app',
    'username' => 'app_service',  // a least-privilege login, never 'sa'
    'password' => '',
    'encrypt'  => true,           // TLS to the server
    'trust_server_certificate' => false,  // verify its certificate (true only for self-signed dev servers)
],
```

For local development/tests, use sqlite:

```php
'database' => ['driver' => 'sqlite', 'database' => ':memory:'],  // or a file path
```

Anything else: provide an explicit `'dsn' => '...'`. You can also construct a
`Connection` from an existing `PDO` (handy in tests).

## `Repository`

[`Repository`](../src/Database/Repository.php) is the base for module data
access. Declare the table (and the primary key, if it isn't `id`):

```php
<?php

namespace bapersbw\Modules\Products;

use bapersbw\Database\Repository;

final class ProductsRepository extends Repository
{
    protected function table(): string { return 'products'; }
    // protected string $primaryKey = 'id';   // override if different

    // add your own domain queries using $this->db:
    public function lowStock(int $threshold): array
    {
        return $this->db->select("SELECT * FROM {$this->table()} WHERE qty < ?", [$threshold]);
    }
}
```

Inherited CRUD:

| Method | SQL |
|---|---|
| `find($id)` | `SELECT * … WHERE id = ?` → row or null |
| `all()` | `SELECT * …` |
| `where(['col' => $v, …])` | `SELECT * … WHERE col = ? AND …` |
| `create(['col' => $v, …])` | `INSERT …` → generated id |
| `update($id, ['col' => $v, …])` | `UPDATE … WHERE id = ?` → affected rows |
| `delete($id)` | `DELETE … WHERE id = ?` → affected rows |
| `paginate($query, Entity::class, $where, $params)` | a sorted/searched/filtered page as entities, see [Data Tables](data-tables.md) |

The generated SQL is portable across MSSQL and sqlite. Values are always bound
as parameters. Column names (the array keys) can't be, so they must be plain
identifiers (`[A-Za-z_][A-Za-z0-9_]*`), and anything else throws
`InvalidArgumentException`. Passing request data straight in therefore can't
inject SQL (BSI CON.10.A9), but pick the fields you accept anyway. For anything
beyond simple CRUD, drop to `$this->db` (the `Connection`) as above, and always
use `?` placeholders.

## Entities

The inherited methods return rows as arrays. Don't hand those arrays to the
rest of the module: turn them into **entities**, plain `final readonly`
classes, in the repository, and give the repository methods typed signatures.

```php
final readonly class Product
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $ownerId,               // column owner_id
        public DateTimeImmutable $createdAt,   // column created_at
        public ProductStatus $status,          // a backed enum, column status
        public bool $archived = false,         // a default is used when the column is absent
    ) {}
}

final class ProductsRepository extends Repository
{
    protected function table(): string { return 'products'; }

    public function get(int $id): ?Product
    {
        return $this->one(Product::class, $this->find($id));
    }

    /** @return list<Product> */
    public function lowStock(int $threshold): array
    {
        return $this->many(Product::class, $this->db->select('SELECT * FROM products WHERE qty < ?', [$threshold]));
    }
}
```

[`Hydrator`](../src/Database/Hydrator.php) (behind `one()`/`many()`) builds the
entity through its constructor:

- column → parameter by name, `snake_case` → `camelCase`, or the exact name;
- values cast to the declared type: `int`, `float`, `bool` (MSSQL `BIT` /
  sqlite `0/1`), `string`, `DateTimeImmutable`, backed enums;
- extra columns are ignored; a missing column without a default, or `NULL` for a
  non-nullable field, throws, so a typo or schema drift fails loudly.

Returned from a handler, an entity becomes JSON with `snake_case` keys and ISO
8601 dates (see [Routing → return values](routing.md#what-a-handler-may-return)),
the same shape as the columns. To leave a field out of the JSON (an internal
flag, a hash), return a purpose-built array or a `JsonSerializable` view instead
of the entity.

**Why not a base model** that loads, saves and serialises itself? It is
convenient at first and then grows into the class everything depends on.
Entities that only hold data, repositories that only run SQL, and policies that
only decide keep each piece small and replaceable, and let two people work on
the same module without colliding.

## How a repository reaches a webservice

A repository's only dependency is the `Connection`, which `Application` binds
into the container. So repositories **autowire** — just declare one in a
webservice constructor:

```php
public function __construct(private readonly ProductsRepository $products) {}
```

No factory, no registration. See
[Creating a Webservice → dependencies](creating-a-webservice.md#step-4--the-webservice).

## Where the connection is wired

In [`Application`](../src/Application.php):

```php
$container->bind(Connection::class, static fn () => new Connection(
    (array) ($config['database'] ?? []),
));
```

`bind` is lazy and memoised — one connection per request, created only if used.

## Schema changes

Tables are created and evolved with [migrations](migrations.md), owned by each
module. Repositories assume the tables already exist.
