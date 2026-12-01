<?php

declare(strict_types=1);

use bapersbw\Auth\Identity;
use bapersbw\Auth\OrgTreeRoleResolver;
use bapersbw\Database\Connection;
use bapersbw\Database\Hydrator;
use bapersbw\Http\Request;
use bapersbw\Modules\Users\User;
use bapersbw\Modules\Users\UsersRepository;
use bapersbw\Policy\Gate;
use bapersbw\Policy\PolicyInterface;
use bapersbw\Policy\ProvidesPolicies;
use bapersbw\Testing\TestClient;
use bapersbw\Webservice;

// ---- The users reference module ---------------------------------------------

/** A client with two users in the database. */
function users_client(): TestClient
{
    $client = client();
    $users = $client->app()->container->get(UsersRepository::class);
    $users->add('alice', 'Alice A.', 'alice@example.test');
    $users->add('bob', 'Bob B.');

    return $client;
}

test('GET /users needs the users.admin role', function (): void {
    $client = users_client();
    $client->actingAs(new Identity('alice'))->get('/users')->assertStatus(403);
    $client->actingAs(new Identity('admin', roles: ['users.admin']))->get('/users')
        ->assertOk()
        ->assertJsonContains([
            'items' => [['username' => 'alice', 'display_name' => 'Alice A.'], ['username' => 'bob']],
            'page' => 1,
            'total' => 2,
        ]);
});

test('entities are returned as snake_case JSON with ISO 8601 dates', function (): void {
    $user = users_client()->actingAs(new Identity('alice'))->get('/users/me')->assertOk()->json();

    assert_same(['id', 'username', 'display_name', 'email', 'created_at'], array_keys($user));
    assert_true(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $user['created_at']) === 1, 'ISO 8601');
});

test('users.view: a user sees their own record but not someone else\'s', function (): void {
    $client = users_client();
    $client->actingAs(new Identity('alice'))->get('/users/1')->assertOk()->assertJsonContains(['username' => 'alice']);
    $client->actingAs(new Identity('alice'))->get('/users/2')->assertStatus(403);
    $client->actingAs(new Identity('admin', roles: ['users.admin']))->get('/users/2')->assertOk();
});

test('POST /users reports invalid fields as 422 with per-field errors', function (): void {
    $client = users_client()->actingAs(new Identity('admin', roles: ['users.admin']));

    $client->post('/users', ['username' => 'alice', 'email' => 'nope'])
        ->assertStatus(422)
        ->assertJsonContains(['status' => 422, 'errors' => ['username' => 'Already taken.', 'email' => 'Not a valid e-mail address.']]);

    $client->post('/users', ['username' => 'carol'])->assertStatus(201)->assertJsonContains(['id' => 3, 'username' => 'carol']);
});

// ---- Hydration ---------------------------------------------------------------

enum FixtureStatus: string
{
    case Active = 'active';
}

final readonly class FixtureEntity
{
    public function __construct(
        public int $id,
        public bool $enabled,
        public FixtureStatus $status,
        public ?string $note = null,
    ) {
    }
}

test('the hydrator casts columns to the entity\'s declared types', function (): void {
    $entity = Hydrator::hydrate(FixtureEntity::class, ['id' => '7', 'enabled' => '1', 'status' => 'active', 'extra' => 'ignored']);

    assert_same(7, $entity->id);
    assert_same(true, $entity->enabled);
    assert_same(FixtureStatus::Active, $entity->status);
    assert_same(null, $entity->note);

    $user = Hydrator::hydrate(User::class, ['id' => 1, 'username' => 'a', 'display_name' => 'A', 'email' => null, 'created_at' => '2026-01-02 03:04:05']);
    assert_same('A', $user->displayName);
    assert_same('2026-01-02', $user->createdAt->format('Y-m-d'));
});

test('the hydrator refuses a row that lacks a required column', function (): void {
    assert_throws(LogicException::class, fn () => Hydrator::hydrate(FixtureEntity::class, ['id' => 1]));
});

// ---- Module-owned policies ---------------------------------------------------

final class FixtureOwnerPolicy implements PolicyInterface
{
    public function authorize(Request $request, array $arguments): bool
    {
        $identity = $request->attribute('identity');

        return $identity instanceof Identity && $identity->id === ($request->attribute('route')->parameters['owner'] ?? null);
    }
}

final class FixturePolicyWebservice extends Webservice implements ProvidesPolicies
{
    public static function policies(): array
    {
        return ['fixture.owner' => FixtureOwnerPolicy::class];
    }

    #[\bapersbw\Attributes\Authorize('fixture.owner')]
    #[\bapersbw\Attributes\Route('GET', '/{owner}')]
    public function show(string $owner): array
    {
        return ['owner' => $owner];
    }
}

final class FixtureDuplicatePolicyWebservice extends Webservice implements ProvidesPolicies
{
    public static function policies(): array
    {
        return ['fixture.owner' => FixtureOwnerPolicy::class];
    }
}

test('a module registers its own policies, which can read the route parameters', function (): void {
    $modules = (require dirname(__DIR__) . '/config/modules.php') + ['things' => FixturePolicyWebservice::class];
    $client = TestClient::create(test_config(), $modules)->actingAs(new Identity('alice'));

    $client->get('/things/alice')->assertOk();
    $client->get('/things/bob')->assertStatus(403);
});

test('two modules claiming the same policy name is a boot error', function (): void {
    $modules = (require dirname(__DIR__) . '/config/modules.php')
        + ['a' => FixturePolicyWebservice::class, 'b' => FixtureDuplicatePolicyWebservice::class];

    assert_throws(LogicException::class, fn () => TestClient::create(test_config(), $modules));
});

// ---- Position-based roles from the org tree -----------------------------------

/**
 * Org:  U:ministry ─ U:dept ─ P:42 (a posting)
 * Roles: "reader" on the ministry (inherits), "ministry.only" on the ministry
 * (not inherited), "clerk" directly on posting 42.
 */
function seed_org(Connection $db): void
{
    $db->execute("INSERT INTO org_tree (node_id, parent_node_id) VALUES ('U:ministry', NULL), ('U:dept', 'U:ministry'), ('P:42', 'U:dept')");
    $db->execute("INSERT INTO roles (id, name) VALUES (1, 'reader'), (2, 'ministry.only'), (3, 'clerk')");
    $db->execute("INSERT INTO role_assignments (node_id, role_id, inherits) VALUES ('U:ministry', 1, 1), ('U:ministry', 2, 0), ('P:42', 3, 0)");
}

test('a posting gets its own roles plus inherited ones from units above', function (): void {
    $client = client();
    $db = $client->app()->container->get(Connection::class);
    seed_org($db);

    $resolver = new OrgTreeRoleResolver($db);
    $roles = $resolver->rolesFor(new Identity('alice', attributes: ['posting_id' => '42'], roles: ['from-idp']));
    sort($roles);

    assert_same(['clerk', 'reader'], $roles);
});

test('org-tree roles replace the provider\'s roles on every request', function (): void {
    $client = client();
    seed_org($client->app()->container->get(Connection::class));

    $client->actingAs(new Identity('alice', roles: ['admin'], attributes: ['posting_id' => '42']))
        ->get('/org/me')
        ->assertOk()
        ->assertJsonContains(['posting_id' => '42', 'roles' => ['clerk', 'reader']]);
});

test('with source org_tree, a user without a posting has no roles (fail closed)', function (): void {
    $resolver = new OrgTreeRoleResolver(new Connection(['driver' => 'sqlite', 'database' => ':memory:']), ['source' => 'org_tree']);

    assert_same([], $resolver->rolesFor(new Identity('alice', roles: ['admin'])));
    assert_same(null, $resolver->rolesFor(new Identity('svc', type: Identity::TYPE_CLIENT, roles: ['x'])), 'clients keep their roles');
});

test('the posting attribute name is configurable', function (): void {
    $client = client();
    $db = $client->app()->container->get(Connection::class);
    seed_org($db);

    $resolver = new OrgTreeRoleResolver($db, ['posting_attribute' => 'urn:oid:1.2.3.dienstposten']);

    assert_same(['clerk', 'reader'], array_values(array_intersect(
        ['clerk', 'reader'],
        $resolver->rolesFor(new Identity('alice', attributes: ['urn:oid:1.2.3.dienstposten' => ['42']])) ?? [],
    )));
});

test('the gate is available from the container', function (): void {
    assert_true(client()->app()->container->get(Gate::class) instanceof Gate);
});
