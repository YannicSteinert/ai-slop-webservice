<?php

declare(strict_types=1);

/**
 * Minimal, dependency-free test harness. `test('name', fn)` registers a case;
 * tests/run.php executes them and reports. Assertions throw on failure, so the
 * TestResponse fluent assertions work here unchanged.
 */

use bapersbw\Application;
use bapersbw\Auth\Session;
use bapersbw\Database\Connection;
use bapersbw\Database\Migrator;
use bapersbw\Testing\TestClient;
use bapersbw\Testing\TestResponse;
use Psr\Log\NullLogger;

/** @var list<array{name: string, fn: callable}> */
$GLOBALS['__tests'] = $GLOBALS['__tests'] ?? [];

function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = ['name' => $name, 'fn' => $fn];
}

/**
 * The production baseline relaxed just enough to run in-process: a fake LDAP
 * user (devuser / secret), an in-memory sqlite database (TestClient migrates
 * it on boot), no HTTPS-only cookie. Tests never depend on a developer's
 * config.local.php for these.
 *
 * @param array<string, mixed> $overrides deep-merged over the result
 * @return array<string, mixed>
 */
function test_config(array $overrides = []): array
{
    $config = require dirname(__DIR__) . '/config/config.php';

    $config['debug'] = false;
    $config['database'] = ['driver' => 'sqlite', 'database' => ':memory:'];
    $config['session']['secure'] = false;
    $config['cors']['allowed_origins'] = ['http://localhost:5173'];
    $config['auth']['default'] = 'ldap';
    $config['auth']['enabled'] = ['ldap', 'saml'];
    $config['auth']['ldap']['fake'] = true;
    // The fake users carry no posting; keep their configured roles.
    $config['roles']['source'] = 'provider';
    $config['auth']['ldap']['users'] = [
        'devuser' => [
            'password' => 'secret',
            'display_name' => 'Dev User',
            'roles' => ['admin'],
            'attributes' => ['email' => 'dev@example.test'],
        ],
    ];

    return array_replace_recursive($config, $overrides);
}

/**
 * A booted Application on a migrated in-memory database, for tests that drive
 * it with raw Requests (e.g. to set clientIp or secure), plus its session.
 *
 * @param array<string, mixed> $overrides see test_config()
 * @return array{0: Application, 1: Session}
 */
function test_app(array $overrides = []): array
{
    $modules = require dirname(__DIR__) . '/config/modules.php';
    $session = new Session(native: false);
    $app = new Application(test_config($overrides), $modules, $session, new NullLogger());
    (new Migrator($app->container->get(Connection::class)))->migrate(Migrator::discover($modules));

    return [$app, $session];
}

function client(?array $config = null, ?array $modules = null): TestClient
{
    return TestClient::create($config ?? test_config(), $modules);
}

/** POST the LDAP login form the way a browser would. */
function ldap_login(TestClient $client, string $username = 'devuser', string $password = 'secret'): TestResponse
{
    return $client->post('/login/ldap/callback', ['username' => $username, 'password' => $password]);
}

function assert_true(bool $condition, string $message = 'Expected true'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($message !== '' ? $message . ' — ' : '') .
            'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true),
        );
    }
}

function assert_throws(string $exceptionClass, callable $fn): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if (!$e instanceof $exceptionClass) {
            throw new RuntimeException("Expected {$exceptionClass}, got " . $e::class . ': ' . $e->getMessage());
        }

        return;
    }

    throw new RuntimeException("Expected {$exceptionClass} to be thrown, but nothing was.");
}
