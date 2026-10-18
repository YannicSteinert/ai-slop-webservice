<?php

declare(strict_types=1);

namespace bapersbw\Testing;

use bapersbw\Application;
use bapersbw\Auth\Identity;
use bapersbw\Auth\Session;
use bapersbw\Auth\TokenStore;
use bapersbw\Database\Connection;
use bapersbw\Database\Migrator;
use bapersbw\Http\Request;
use bapersbw\ModuleMap;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Boots the application with an in-memory session and drives it like an HTTP
 * client. Each webservice is a self-contained API, so a test can boot with just
 * the modules it needs.
 *
 * With an in-memory sqlite database (as tests/support.php configures), the
 * module migrations are applied on boot, so DB-backed features — OAuth tokens,
 * throttling — work as in production.
 *
 *   $client = TestClient::create();
 *   $client->actingAs(new Identity('alice', roles: ['admin']))->get('/users/5');
 *   $client->withToken($accessToken)->get('/users');
 */
final class TestClient
{
    /** @var array<string, string> */
    private array $defaultHeaders = [];

    /** @param list<string> $moduleScopes the booted modules' scopes, granted by actingAs() */
    public function __construct(
        private readonly Application $app,
        private readonly array $moduleScopes = [],
    ) {
    }

    /**
     * @param array<string, mixed>|null       $config  Defaults to config/config.php.
     * @param array<string, class-string>|null $modules Defaults to config/modules.php.
     */
    public static function create(?array $config = null, ?array $modules = null, ?LoggerInterface $logger = null): self
    {
        $root = dirname(__DIR__, 2);
        $config ??= require $root . '/config/config.php';
        $modules ??= ModuleMap::load($config);

        $app = new Application($config, $modules, new Session(native: false), $logger ?? new NullLogger());

        $database = (array) ($config['database'] ?? []);
        if (($database['driver'] ?? '') === 'sqlite' && ($database['database'] ?? '') === ':memory:') {
            (new Migrator($app->container->get(Connection::class)))->migrate(Migrator::discover($modules));
        }

        return new self($app, array_map('strtolower', array_keys($modules)));
    }

    /**
     * One app module as a standalone API: the platform modules (login, oauth,
     * org) plus module $name, nothing else. Proves the module needs no other
     * app module:
     *
     *   TestClient::forModule('users')->actingAs(new Identity('alice'))->get('/users/me');
     *
     * @param array<string, mixed>|null $config Defaults to config/config.php.
     */
    public static function forModule(string $name, ?array $config = null, ?LoggerInterface $logger = null): self
    {
        $root = dirname(__DIR__, 2);
        $config ??= require $root . '/config/config.php';

        return self::create($config, ModuleMap::standalone(require $root . '/config/modules.php', $name), $logger);
    }

    /**
     * The booted application, e.g. to seed data through a repository:
     *   $client->app()->container->get(UsersRepository::class)->add('alice');
     */
    public function app(): Application
    {
        return $this->app;
    }

    /**
     * Act as $identity: issue a real bearer token for it (the API accepts
     * nothing else) and send it on subsequent requests. Needs the database.
     *
     * The token's client is granted $scopes, by default the scope of every
     * booted module; pass a narrower list to test a scope denial.
     *
     * @param list<string>|null $scopes
     */
    public function actingAs(Identity $identity, ?array $scopes = null): self
    {
        $store = $this->app->container->get(TokenStore::class);
        $redirectUri = 'https://test.invalid/callback';
        $client = $store->createClient('TestClient', [$redirectUri], $scopes ?? $this->moduleScopes);
        $code = $store->createAuthCode($client['client_id'], $redirectUri, $identity, null, null);
        $tokens = $store->redeemAuthCode($code, $client['client_id'], $redirectUri, null);

        return $this->withToken((string) ($tokens['access_token'] ?? ''));
    }

    /** Send a bearer token on subsequent requests (inward/OAuth2 path). */
    public function withToken(string $token): self
    {
        $this->defaultHeaders['authorization'] = 'Bearer ' . $token;

        return $this;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    public function request(string $method, string $path, array $body = [], array $query = [], array $headers = []): TestResponse
    {
        $request = new Request(
            method: strtoupper($method),
            path: $path,
            query: $query,
            body: $body,
            headers: array_merge($this->defaultHeaders, array_change_key_case($headers)),
        );

        return new TestResponse($this->app->handle($request));
    }

    /** @param array<string, string> $query */
    public function get(string $path, array $query = []): TestResponse
    {
        return $this->request('GET', $path, [], $query);
    }

    /** @param array<string, mixed> $body */
    public function post(string $path, array $body = []): TestResponse
    {
        return $this->request('POST', $path, $body);
    }

    /** @param array<string, mixed> $body */
    public function put(string $path, array $body = []): TestResponse
    {
        return $this->request('PUT', $path, $body);
    }

    public function delete(string $path): TestResponse
    {
        return $this->request('DELETE', $path);
    }
}
