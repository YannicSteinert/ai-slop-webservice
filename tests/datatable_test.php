<?php

declare(strict_types=1);

use bapersbw\Auth\Identity;
use bapersbw\Database\Connection;
use bapersbw\DataTable\Column;
use bapersbw\DataTable\DataTable;
use bapersbw\DataTable\Paginator;
use bapersbw\DataTable\TableQuery;
use bapersbw\Exceptions\ValidationException;
use bapersbw\OpenApi\OpenApiGenerator;

// Data tables: src/DataTable (definition, query parsing, SQL) and their use
// through #[Paginated] in the users module.

enum DtStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}

class DtTicketsTable extends DataTable
{
    public function from(): string
    {
        return 'tickets t LEFT JOIN units u ON u.id = t.unit_id';
    }

    public function select(): string
    {
        return 't.*, u.name AS unit_name';
    }

    public function key(): string
    {
        return 't.id';
    }

    public function columns(): array
    {
        return [
            Column::int('id', 't.id')->sortable()->filterable(),
            Column::string('title', 't.title')->sortable()->searchable()->filterable(),
            Column::enum('status', DtStatus::class, 't.status')->sortable()->filterable(),
            Column::int('priority', 't.priority')->sortable()->filterable(),
            Column::bool('urgent', 't.urgent')->filterable(),
            Column::date('due', 't.due')->sortable()->filterable(),
            Column::string('unit_name', 'u.name')->sortable()->searchable(),
        ];
    }

    public function defaultSort(): string
    {
        return '-priority';
    }

    public function perPage(): int
    {
        return 3;
    }

    public function maxPerPage(): int
    {
        return 5;
    }
}

function dt_db(): Connection
{
    $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
    $db->execute('CREATE TABLE units (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
    $db->execute('CREATE TABLE tickets (id INTEGER PRIMARY KEY, title TEXT NOT NULL, status TEXT NOT NULL, priority INTEGER NOT NULL, urgent INTEGER NOT NULL, due TEXT NULL, unit_id INTEGER NULL)');
    $db->execute("INSERT INTO units (id, name) VALUES (1, 'Finance'), (2, 'IT [Support]')");
    $rows = [
        [1, 'Printer broken', 'open', 2, 1, '2026-12-01', 2],
        [2, 'Budget 2027', 'open', 3, 0, '2026-12-15', 1],
        [3, 'Invoice 100% paid', 'closed', 1, 0, null, 1],
        [4, 'VPN slow', 'open', 2, 0, '2026-11-20', 2],
        [5, 'new_laptop request', 'closed', 2, 1, '2027-01-10', 2],
        [6, 'Travel costs', 'open', 1, 0, null, null],
    ];
    foreach ($rows as $row) {
        $db->execute('INSERT INTO tickets VALUES (?, ?, ?, ?, ?, ?, ?)', $row);
    }

    return $db;
}

/** @return list<int> the ids on the page */
function dt_ids(array $params, string $where = '', array $bindings = []): array
{
    $page = (new Paginator(dt_db()))->paginate(TableQuery::fromArray($params, new DtTicketsTable()), $where, $bindings);

    return array_map(static fn (array $row) => (int) $row['id'], $page->items);
}

/** @return array<string, string> the validation errors */
function dt_errors(array $params): array
{
    try {
        TableQuery::fromArray($params, new DtTicketsTable());
    } catch (ValidationException $e) {
        return $e->errors();
    }
    throw new RuntimeException('expected a ValidationException');
}

test('data table: pages, totals and the default sort with the key as tie-breaker', function (): void {
    $paginator = new Paginator(dt_db());
    $table = new DtTicketsTable();

    $first = $paginator->paginate(TableQuery::fromArray([], $table));
    assert_same([2, 1, 4], array_map(static fn ($r) => (int) $r['id'], $first->items)); // -priority, then id
    assert_same([6, 1, 3, 2], [$first->total, $first->page, $first->perPage, $first->totalPages]);
    assert_same('IT [Support]', $first->items[1]['unit_name']);

    assert_same([5, 3, 6], dt_ids(['page' => '2']));
    assert_same([], dt_ids(['page' => '9']));
    assert_same([2, 1, 4, 5, 3], dt_ids(['per_page' => '5']));
});

test('data table: sort by several columns, descending with "-"', function (): void {
    assert_same([6, 3, 5, 4, 1], dt_ids(['sort' => 'priority,-id', 'per_page' => '5']));
    assert_same([2, 3, 1, 6, 4], dt_ids(['sort' => 'title', 'per_page' => '5'])); // sqlite: binary, "new_…" last
    assert_same([3, 6, 4], dt_ids(['sort' => 'due'])); // NULLs first (by id), then the earliest
});

test('data table: search needs every word in some searchable column, wildcards are literal', function (): void {
    assert_same([1, 4, 5], dt_ids(['search' => 'it', 'sort' => 'id'])); // the joined unit "IT [Support]"
    assert_same([1], dt_ids(['search' => 'printer support']));
    assert_same([3], dt_ids(['search' => '100%']));
    assert_same([5], dt_ids(['search' => 'new_']));
    assert_same([1, 4, 5], dt_ids(['search' => '[support]', 'sort' => 'id']));
    assert_same([3], dt_ids(['search' => '%']));
    assert_same([], dt_ids(['search' => 'p_id']));
});

test('data table: filters with each operator, ANDed', function (): void {
    assert_same([1, 2, 4, 6], dt_ids(['filter' => ['status' => 'open'], 'sort' => 'id', 'per_page' => '5']));
    assert_same([3, 5], dt_ids(['filter' => ['status' => ['ne' => 'open']], 'sort' => 'id']));
    assert_same([1, 5], dt_ids(['filter' => ['urgent' => 'true'], 'sort' => 'id']));
    assert_same([2, 4], dt_ids(['filter' => ['id' => ['in' => '2,4,99']], 'sort' => 'id']));
    assert_same([2, 4], dt_ids(['filter' => ['id' => ['in' => ['2', '4']]], 'sort' => 'id']));
    assert_same([1, 4, 5], dt_ids(['filter' => ['priority' => ['gte' => '2', 'lt' => '3']], 'sort' => 'id']));
    assert_same([1, 2], dt_ids(['filter' => ['due' => ['gte' => '2026-12-01', 'lte' => '2026-12-31']], 'sort' => 'id']));
    assert_same([3, 6], dt_ids(['filter' => ['due' => ['null' => 'true']], 'sort' => 'id']));
    assert_same([3], dt_ids(['filter' => ['title' => ['contains' => '100%']]]));
    assert_same([5], dt_ids(['filter' => ['title' => ['starts' => 'new_']]]));
    assert_same([4], dt_ids(['filter' => ['status' => 'open', 'title' => ['starts' => 'v']]]));
});

test('data table: the repository condition always applies', function (): void {
    assert_same([2, 3], dt_ids(['sort' => 'id'], 't.unit_id = ?', [1]));
    // ...and a filter can only narrow it further.
    assert_same([], dt_ids(['filter' => ['id' => '1']], 't.unit_id = ?', [1]));
});

test('data table: invalid input is a 422 per parameter', function (): void {
    assert_same(['page', 'per_page'], array_keys(dt_errors(['page' => '0', 'per_page' => '6'])));
    assert_true(str_contains(dt_errors(['sort' => 'urgent'])['sort'], 'Sortable: id, title'), 'lists sortable');
    assert_true(isset(dt_errors(['sort' => 'id,id'])['sort']), 'duplicate');
    assert_true(isset(dt_errors(['sort' => ['id']])['sort']), 'array');
    assert_true(isset(dt_errors(['search' => str_repeat('x', 101)])['search']), 'too long');
    assert_true(isset(dt_errors(['search' => implode(' ', range(1, 11))])['search']), 'too many words');
    assert_true(str_contains(dt_errors(['filter' => ['unit_name' => 'IT']])['filter.unit_name'], 'Filterable:'), 'not filterable');
    assert_same('One of: open, closed.', dt_errors(['filter' => ['status' => 'pending']])['filter.status']);
    assert_true(str_contains(dt_errors(['filter' => ['status' => ['gt' => 'open']]])['filter.status'], 'Unknown operator'), 'op');
    assert_true(isset(dt_errors(['filter' => ['priority' => 'high']])['filter.priority']), 'int');
    assert_true(isset(dt_errors(['filter' => ['due' => '2026-02-30']])['filter.due']), 'date');
    assert_true(isset(dt_errors(['filter' => ['urgent' => 'maybe']])['filter.urgent']), 'bool');
    assert_true(isset(dt_errors(['filter' => ['id' => ['in' => implode(',', range(1, 101))]]])['filter.id']), 'in limit');
    assert_true(isset(dt_errors(['filter' => 'x'])['filter']), 'not an array');
});

test('data table: a definition mistake fails loudly, not as a 422', function (): void {
    foreach ([
        static fn () => Column::int('id')->searchable(),
        static fn () => Column::string('Bad Name'),
        static fn () => TableQuery::fromArray([], new class extends DtTicketsTable {
            public function defaultSort(): string
            {
                return 'urgent';
            }
        }),
    ] as $mistake) {
        try {
            $mistake();
            throw new RuntimeException('expected a LogicException');
        } catch (LogicException) {
        }
    }
});

test('data table: GET /users is sortable, searchable and filterable over HTTP', function (): void {
    $client = client();
    $users = $client->app()->container->get(\bapersbw\Modules\Users\UsersRepository::class);
    foreach (['carol', 'alice', 'bob', 'dave'] as $name) {
        $users->add($name, ucfirst($name), $name . '@example.test');
    }
    $admin = $client->actingAs(new Identity('admin', roles: ['users.admin']));

    $page = $admin->get('/users', ['per_page' => '2', 'page' => '2'])->assertOk()->json();
    assert_same(['carol', 'dave'], array_column($page['items'], 'username'));
    assert_same(['items', 'page', 'per_page', 'total', 'total_pages'], array_keys($page));
    assert_same([2, 2, 4, 2], [$page['page'], $page['per_page'], $page['total'], $page['total_pages']]);

    assert_same(['dave', 'carol'], array_column($admin->get('/users', ['sort' => '-username', 'per_page' => '2'])->json()['items'], 'username'));
    assert_same(['bob'], array_column($admin->get('/users', ['search' => 'BOB@'])->json()['items'], 'username'));
    assert_same(['alice', 'bob'], array_column($admin->get('/users', ['filter' => ['username' => ['in' => 'bob,alice']]])->json()['items'], 'username'));

    $admin->get('/users', ['sort' => 'password'])->assertStatus(422)->assertJsonContains(['errors' => ['sort' => 'Cannot sort by "password". Sortable: id, username, display_name, email, created_at.']]);
});

test('data table: OpenAPI lists the query parameters and types the page', function (): void {
    $document = (new OpenApiGenerator())->generate(['users' => \bapersbw\Modules\Users\UsersWebservice::class]);
    $operation = $document['paths']['/users']['get'];

    assert_same(['page', 'per_page', 'sort', 'search', 'filter'], array_column($operation['parameters'], 'name'));
    assert_same('#/components/schemas/UserPage', $operation['responses']['200']['content']['application/json']['schema']['$ref']);
    assert_same('#/components/schemas/User', $document['components']['schemas']['UserPage']['properties']['items']['items']['$ref']);
    assert_true(isset($operation['responses']['422']), '422');
    $filter = $operation['parameters'][4];
    assert_same(['deepObject', ['id', 'username', 'email', 'created_at']], [$filter['style'], array_keys($filter['schema']['properties'])]);
});
