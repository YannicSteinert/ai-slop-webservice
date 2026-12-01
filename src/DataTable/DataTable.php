<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

use LogicException;

/**
 * Defines a paged list a front-end can sort, search and filter, as one small
 * class per list, next to the repository that runs it:
 *
 *   final class UsersTable extends DataTable
 *   {
 *       public function from(): string { return 'users'; }
 *
 *       public function columns(): array
 *       {
 *           return [
 *               Column::int('id')->sortable()->filterable(),
 *               Column::string('username')->sortable()->searchable()->filterable(),
 *               Column::dateTime('created_at')->sortable()->filterable(),
 *           ];
 *       }
 *
 *       public function defaultSort(): string { return 'username'; }
 *   }
 *
 * The route names it with #[Paginated(UsersTable::class)], which validates the
 * query string into a {@see TableQuery} and documents it in OpenAPI; the
 * repository turns that into a {@see Page} with Repository::paginate().
 *
 * Only what is declared here can be sorted, searched or filtered, and every
 * value is bound as a parameter: the request picks from this whitelist, it
 * never supplies SQL. The class takes no constructor arguments.
 */
abstract class DataTable
{
    /** @var array<string, Column>|null */
    private ?array $byName = null;

    /**
     * The FROM clause: a table, joins, or `(SELECT …) AS t` for grouped data.
     * Row-level restrictions ("only my org unit") are not part of the
     * definition: pass them to Repository::paginate() as its `where`.
     */
    abstract public function from(): string;

    /** @return list<Column> */
    abstract public function columns(): array;

    /** The SELECT list; the rows are hydrated into the handler's entity. */
    public function select(): string
    {
        return '*';
    }

    /**
     * A unique SQL expression, sorted on last so pages never overlap or skip
     * rows when the chosen sort has ties.
     */
    public function key(): string
    {
        return 'id';
    }

    /** In `sort` syntax, e.g. "-created_at,username"; '' = by key only. */
    public function defaultSort(): string
    {
        return '';
    }

    public function perPage(): int
    {
        return 25;
    }

    public function maxPerPage(): int
    {
        return 100;
    }

    final public function column(string $name): ?Column
    {
        return $this->byName()[$name] ?? null;
    }

    /** @return list<Column> */
    final public function sortableColumns(): array
    {
        return array_values(array_filter($this->byName(), static fn (Column $c) => $c->sortable));
    }

    /** @return list<Column> */
    final public function searchableColumns(): array
    {
        return array_values(array_filter($this->byName(), static fn (Column $c) => $c->searchable));
    }

    /** @return list<Column> */
    final public function filterableColumns(): array
    {
        return array_values(array_filter($this->byName(), static fn (Column $c) => $c->filterable));
    }

    /** @return array<string, Column> */
    private function byName(): array
    {
        if ($this->byName === null) {
            $this->byName = [];
            foreach ($this->columns() as $column) {
                if (isset($this->byName[$column->name])) {
                    throw new LogicException(static::class . ": column [{$column->name}] is defined twice.");
                }
                $this->byName[$column->name] = $column;
            }
            if ($this->perPage() < 1 || $this->perPage() > $this->maxPerPage()) {
                throw new LogicException(static::class . ': perPage() must be between 1 and maxPerPage().');
            }
        }

        return $this->byName;
    }
}
