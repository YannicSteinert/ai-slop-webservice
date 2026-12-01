<?php

declare(strict_types=1);

namespace bapersbw\Database;

use bapersbw\DataTable\DataTable;
use bapersbw\DataTable\Page;
use bapersbw\DataTable\Paginator;
use bapersbw\DataTable\TableQuery;

/**
 * Base class for module data access. A repository owns one table and offers
 * simple CRUD returning plain arrays (not an ORM). Subclasses declare the table
 * and, if needed, the primary key.
 *
 * The SQL is portable across MSSQL and sqlite; use the {@see Connection}
 * directly for anything more involved.
 *
 * Repositories are autowired (they only need a Connection), so a module's
 * webservice can declare one in its constructor.
 *
 * Values are always bound as parameters. Column names can't be, so they are
 * checked against a strict identifier pattern: passing request data straight
 * through (`create($request->body)`) can't inject SQL (BSI CON.10.A9) — though
 * a handler should still pick the fields it accepts.
 */
abstract class Repository
{
    protected string $primaryKey = 'id';

    public function __construct(
        protected readonly Connection $db,
    ) {
    }

    /** The table this repository operates on. */
    abstract protected function table(): string;

    /** @return array<string, mixed>|null */
    public function find(int|string $id): ?array
    {
        return $this->db->selectOne(
            "SELECT * FROM {$this->table()} WHERE {$this->primaryKey} = ?",
            [$id],
        );
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->select("SELECT * FROM {$this->table()}");
    }

    /**
     * @param array<string, mixed> $conditions column => value (ANDed together)
     * @return list<array<string, mixed>>
     */
    public function where(array $conditions): array
    {
        if ($conditions === []) {
            return $this->all();
        }

        $clauses = [];
        foreach (array_keys($conditions) as $column) {
            $clauses[] = $this->column($column) . ' = ?';
        }

        return $this->db->select(
            "SELECT * FROM {$this->table()} WHERE " . implode(' AND ', $clauses),
            array_values($conditions),
        );
    }

    /**
     * Insert a row and return the generated id.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): string
    {
        $columns = array_map($this->column(...), array_keys($data));
        $placeholders = array_fill(0, count($columns), '?');

        return $this->db->insert(
            "INSERT INTO {$this->table()} (" . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
            array_values($data),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return int affected rows
     */
    public function update(int|string $id, array $data): int
    {
        $assignments = [];
        foreach (array_keys($data) as $column) {
            $assignments[] = $this->column($column) . ' = ?';
        }

        return $this->db->execute(
            "UPDATE {$this->table()} SET " . implode(', ', $assignments) . " WHERE {$this->primaryKey} = ?",
            [...array_values($data), $id],
        );
    }

    /** @return int affected rows */
    public function delete(int|string $id): int
    {
        return $this->db->execute(
            "DELETE FROM {$this->table()} WHERE {$this->primaryKey} = ?",
            [$id],
        );
    }

    /**
     * A row as a typed entity (see {@see Hydrator}), or null for no row:
     *   return $this->one(User::class, $this->find($id));
     *
     * @template T of object
     * @param class-string<T>           $class
     * @param array<string, mixed>|null $row
     * @return T|null
     */
    protected function one(string $class, ?array $row): ?object
    {
        return $row === null ? null : Hydrator::hydrate($class, $row);
    }

    /**
     * Rows as typed entities:
     *   return $this->many(User::class, $this->all());
     *
     * @template T of object
     * @param class-string<T>            $class
     * @param list<array<string, mixed>> $rows
     * @return list<T>
     */
    protected function many(string $class, array $rows): array
    {
        return Hydrator::hydrateAll($class, $rows);
    }

    /**
     * A page of a {@see DataTable} as typed entities, sorted, searched and
     * filtered as the {@see TableQuery} says:
     *
     *   return $this->paginate($query, User::class);
     *   return $this->paginate($query, Ticket::class, 'org_unit_id = ?', [$orgUnitId]);
     *
     * `$where` is ANDed to whatever the request asked for, so row-level access
     * can't be filtered away by the front-end.
     *
     * @template T of object
     * @param class-string<T>                   $class
     * @param list<int|float|string|null>       $params positional, for `$where`
     * @return Page<T>
     */
    protected function paginate(TableQuery $query, string $class, string $where = '', array $params = []): Page
    {
        return (new Paginator($this->db))
            ->paginate($query, $where, $params)
            ->map(static fn (array $row) => Hydrator::hydrate($class, $row));
    }

    /** A column name, or an exception if it isn't a plain identifier. */
    private function column(int|string $name): string
    {
        if (!is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid column name.');
        }

        return $name;
    }
}
