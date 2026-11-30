<?php

declare(strict_types=1);

use bapersbw\Attributes\AllowAnonymous;
use bapersbw\Attributes\Route;
use bapersbw\Auth\Identity;
use bapersbw\Http\Request;
use bapersbw\Testing\TestClient;
use bapersbw\Webservice;

/**
 * A test-only module, so the router is tested independently of the example
 * modules (which change with the application).
 */
final class RoutingFixtureWebservice extends Webservice
{
    #[Route('GET', '/')]
    public function index(): array
    {
        return ['items' => [['id' => 1]]];
    }

    #[Route('POST', '/')]
    public function store(Request $request): array
    {
        return ['name' => $request->input('name')];
    }

    #[Route('GET', '/{id}/show')]
    public function show(int $id): array
    {
        return ['id' => $id];
    }

    #[Route('GET', '/{group_id}/members/{user_id}')]
    public function member(int $group_id, int $user_id): array
    {
        return ['group_id' => $group_id, 'user_id' => $user_id];
    }

    #[Route('GET', '/code/{code:[A-Z]{2}\d+}')]
    public function code(string $code): array
    {
        return ['code' => $code];
    }

    #[Route('GET', '/whoami')]
    public function whoami(Identity $identity): array
    {
        return ['id' => $identity->id];
    }

    #[AllowAnonymous]
    #[Route('GET', '/maybe')]
    public function maybe(?Identity $identity): array
    {
        return ['signed_in' => $identity !== null];
    }

    #[AllowAnonymous]
    #[Route('GET', '/must')]
    public function must(Identity $identity): array
    {
        return ['id' => $identity->id];
    }
}

function routing_client(): TestClient
{
    $modules = (require dirname(__DIR__) . '/config/modules.php') + ['fixture' => RoutingFixtureWebservice::class];

    return TestClient::create(test_config(), $modules);
}

/** The fixture routes are deny-by-default, so routing is exercised as a signed-in user. */
function signed_in(): TestClient
{
    return routing_client()->actingAs(new Identity('alice'));
}

test('GET on the module root reaches its "/" route', function (): void {
    signed_in()->get('/fixture')->assertOk()->assertJsonContains(['items' => [['id' => 1]]]);
});

test('single path parameter is bound and cast to int', function (): void {
    signed_in()->get('/fixture/5/show')->assertOk()->assertJsonContains(['id' => 5]);
});

test('a non-integer int parameter is rejected with 400', function (): void {
    signed_in()->get('/fixture/abc/show')->assertStatus(400);
});

test('multiple path parameters are bound in order', function (): void {
    signed_in()->get('/fixture/7/members/42')->assertOk()->assertJsonContains(['group_id' => 7, 'user_id' => 42]);
});

test('a regex constraint (with braces) limits what a parameter matches', function (): void {
    signed_in()->get('/fixture/code/AB12')->assertOk()->assertJsonContains(['code' => 'AB12']);
    signed_in()->get('/fixture/code/ab12')->assertStatus(404);
});

test('POST body is available to the handler', function (): void {
    signed_in()->post('/fixture', ['name' => 'Grace Hopper'])->assertOk()->assertJsonContains(['name' => 'Grace Hopper']);
});

test('the caller is injected by an Identity parameter', function (): void {
    signed_in()->get('/fixture/whoami')->assertOk()->assertJsonContains(['id' => 'alice']);
});

test('a nullable Identity on an anonymous route is null for anonymous callers', function (): void {
    routing_client()->get('/fixture/maybe')->assertOk()->assertJsonContains(['signed_in' => false]);
    signed_in()->get('/fixture/maybe')->assertOk()->assertJsonContains(['signed_in' => true]);
});

test('a required Identity on an anonymous route answers 401 for anonymous callers', function (): void {
    routing_client()->get('/fixture/must')->assertStatus(401);
});

test('unknown module is a 404', function (): void {
    routing_client()->get('/nope')->assertStatus(404);
});

test('unknown route in a known module is a 404', function (): void {
    signed_in()->get('/fixture/5/unknown')->assertStatus(404);
});

test('wrong method is a 405', function (): void {
    signed_in()->delete('/fixture/5/show')->assertStatus(405);
});

test('the base path is only stripped at a segment boundary', function (): void {
    $_SERVER['REQUEST_URI'] = '/apiX/users';
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    try {
        assert_same('/apiX/users', Request::fromGlobals()->path);
        $_SERVER['REQUEST_URI'] = '/api/users';
        assert_same('/users', Request::fromGlobals()->path);
    } finally {
        unset($_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME']);
    }
});

/** A submodule of the fixture, mounted as "fixture/sub". */
final class RoutingFixtureSubWebservice extends Webservice
{
    #[Route('GET', '/')]
    public function index(): array
    {
        return ['from' => 'sub'];
    }

    #[Route('GET', '/{id:\d+}')]
    public function show(int $id): array
    {
        return ['from' => 'sub', 'id' => $id];
    }
}

function submodule_client(): TestClient
{
    $modules = (require dirname(__DIR__) . '/config/modules.php') + [
        'fixture' => RoutingFixtureWebservice::class,
        'fixture/sub' => RoutingFixtureSubWebservice::class,
    ];

    return TestClient::create(test_config(), $modules);
}

test('a submodule key routes its prefix to its own webservice', function (): void {
    $client = submodule_client()->actingAs(new Identity('alice'));

    $client->get('/fixture/sub')->assertOk()->assertJsonContains(['from' => 'sub']);
    $client->get('/fixture/sub/3')->assertOk()->assertJsonContains(['from' => 'sub', 'id' => 3]);
    $client->get('/fixture/5/show')->assertOk()->assertJsonContains(['id' => 5]); // the module's own routes still work
});

test('a submodule is called with its module\'s scope', function (): void {
    submodule_client()->actingAs(new Identity('alice'), ['fixture'])->get('/fixture/sub')->assertOk();
    submodule_client()->actingAs(new Identity('alice'), ['users'])->get('/fixture/sub')->assertStatus(403);
});

test('modules.enabled names the module, which serves all its submodules', function (): void {
    $modules = ['login' => bapersbw\Modules\Login\LoginWebservice::class, 'a/x' => RoutingFixtureSubWebservice::class, 'a/y' => RoutingFixtureSubWebservice::class, 'b' => RoutingFixtureWebservice::class];

    assert_same(['login', 'a/x', 'a/y'], array_keys(bapersbw\ModuleMap::forDeployment($modules, ['modules' => ['enabled' => ['a']]])));
    assert_same(['login', 'a/x', 'a/y'], array_keys(bapersbw\ModuleMap::forDeployment($modules, ['modules' => ['enabled' => ['a/x']]])));
});
