# Testing

Tests are dependency-free: a tiny runner plus an in-process HTTP client. No
PHPUnit, no web server. Because each module is a self-contained API, you can
test it in isolation.

## Running

```bash
composer test          # = php tests/run.php
composer check         # lint + tests, what CI runs
```

The runner ([`tests/run.php`](../tests/run.php)) loads every `tests/*_test.php`,
executes the registered cases and exits non-zero if any fail (CI-friendly).

The suite needs **`pdo_sqlite`** (bundled with most PHP builds; otherwise run
`php -d extension=pdo_sqlite tests/run.php`). Every test app runs on an
in-memory sqlite database with all module migrations applied, so tokens,
throttling and repositories behave as in production.

## Writing a test

A test file registers cases with `test('name', fn)` (from
[`tests/support.php`](../tests/support.php)). Assertions throw on failure.

```php
// tests/products_test.php
<?php

use bapersbw\Auth\Identity;

test('GET /products returns a list', function (): void {
    client()->actingAs(new Identity('alice'))
        ->get('/products')
        ->assertOk()
        ->assertJsonContains(['products' => []]);
});
```

Tests always run against the committed baseline config plus `test_config()`,
never your `config.local.php`: the runner defines `BAPERSBW_BASELINE_CONFIG`,
which makes `config/config.php` skip the overlay. A test that passes on your
machine passes on everyone's, and in CI.

Helpers available in every test:

| Helper | Use |
|---|---|
| `client($config = null, $modules = null)` | a fresh `TestClient` on `test_config()` |
| `test_config($overrides = [])` | the production config relaxed for tests: fake LDAP user `devuser`/`secret`, in-memory sqlite, no HTTPS-only cookie, `roles.source = provider` (identities keep the roles you give them) |
| `test_app($overrides = [])` | `[$app, $session]`: a migrated `Application` to drive with raw `Request`s (e.g. to set `clientIp` or `secure`) |
| `ldap_login($client, $user = 'devuser', $pass = 'secret')` | POST the LDAP login form |
| `assert_true($cond, $msg = '')` | assert a boolean |
| `assert_same($expected, $actual, $msg = '')` | strict equality |
| `assert_throws($class, $fn)` | assert `$fn` throws that exception type |

`test_config()` overrides merge recursively into associative arrays. For lists
(e.g. `auth.enabled`), set the key on the returned array instead.

## The `TestClient`

[`TestClient`](../src/Testing/TestClient.php) boots the whole `Application` with
an **in-memory session**, a `NullLogger` and (with in-memory sqlite) the module
migrations applied, then lets you drive it:

```php
$client = client()->actingAs(new Identity('alice'));

$client->get('/users/5');
$client->post('/users', ['username' => 'grace']);
$client->put('/users/5', ['name' => 'Ada']);
$client->delete('/users/5');
$client->request('PATCH', '/users/5', body: [...], query: [...], headers: [...]);
```

Each call returns a [`TestResponse`](../src/Testing/TestResponse.php).

`$client->app()` is the booted `Application`, e.g. to seed data:

```php
$client = client();
$client->app()->container->get(UsersRepository::class)->add('alice');
```

To test framework behaviour without depending on a real module, declare a
small fixture webservice in the test file and mount it next to the real ones
(see [`tests/routing_test.php`](../tests/routing_test.php)):

```php
$modules = (require dirname(__DIR__) . '/config/modules.php') + ['fixture' => MyFixtureWebservice::class];
$client = TestClient::create(test_config(), $modules);
```

### Authenticated requests

The API only accepts bearer tokens:

```php
use bapersbw\Auth\Identity;

// Issue a real token for an identity (via the OAuth code flow, no login):
client()->actingAs(new Identity('alice', roles: ['admin']))
    ->get('/users')->assertOk();

// Or send a token you obtained yourself from POST /oauth/token:
client()->withToken($accessToken)->get('/users')->assertOk();
```

### The login session

One `TestClient` keeps a single in-memory session across requests, so the
login handshake carries over. It's never an API credential:

```php
$client = client();
ldap_login($client)->assertOk();             // POSTs the login form → login session
$client->get('/users')->assertStatus(401);   // the API still wants a token
```

[`tests/oauth_test.php`](../tests/oauth_test.php) runs the full
authorize → login → code → token flow.

## Assertions — `TestResponse`

| Method | Checks / returns |
|---|---|
| `assertStatus($code)` | the HTTP status |
| `assertOk()` | status is 200 |
| `assertHeader($name, $value = null)` | a header is present (and equals `$value`) |
| `assertJsonContains([...])` | the JSON body contains these keys/values (recursive subset) |
| `status()` / `body()` / `header($n)` / `json()` | raw accessors |

All assertions return `$this`, so they chain.

## Testing with a custom config

```php
$config = test_config();
$config['auth']['enabled'] = ['ldap'];          // disable SAML for this test

client($config)->get('/login/saml')->assertStatus(404);
```

You can also boot with a **subset of modules** to test one in isolation:

```php
client(modules: ['products' => ProductsWebservice::class])->get('/products');
```

## Asserting on logs

Pass a capturing PSR-3 logger to `TestClient::create()`:

```php
use Psr\Log\AbstractLogger;

$logger = new class extends AbstractLogger {
    public array $records = [];
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
    }
};

ldap_login(TestClient::create(test_config(), logger: $logger), 'devuser', 'wrong');

// then assert $logger->records contains a 'warning' with 'Login failed'
```

See [`tests/logging_test.php`](../tests/logging_test.php) for a complete example.

## Database-backed tests

Use the migrated database of a test app, or build your own sqlite
`Connection`. See [`tests/database_test.php`](../tests/database_test.php):

```php
$db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->execute('CREATE TABLE widgets (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
$repo = new class ($db) extends Repository {
    protected function table(): string { return 'widgets'; }
};
$id = (int) $repo->create(['name' => 'Gear']);
assert_same('Gear', $repo->find($id)['name']);
```

## What the suite covers

Besides routing, login, OAuth and the database layer,
[`tests/security_test.php`](../tests/security_test.php) pins down each BSI
measure: deny-by-default, lockouts, session timeouts, security headers, the
SAML request binding, token revocation and maximum login lifetime, redirect
validation and SQL identifier checks. See [security.md](security.md).
