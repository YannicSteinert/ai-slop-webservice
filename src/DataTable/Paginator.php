<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

use bapersbw\Database\Connection;
use LogicException;

/**
 * Runs a {@see TableQuery} against the database: one COUNT and one page of
 * rows, on MSSQL (OFFSET … FETCH) and sqlite (LIMIT … OFFSET).
 *
 * Repositories use it through Repository::paginate(); use it directly only
 * where rows are needed as arrays.
 *
 * The SQL is assembled from the definition's own expressions; everything from
 * the request is a bound parameter, except page and size, which are validated
 * integers (MSSQL rejects parameters in OFFSET/FETCH).
 */
final class Paginator
{
    private const LIKE_ESCAPE = " ESCAPE '\\'";

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    /**
     * @param string                $where  an extra condition ANDed to the request's
     *                                      (row-level access: "org_unit_id = ?")
     * @param list<int|float|string|null> $params its positional parameters
     * @return Page<array<string, mixed>>
     */
    public function paginate(TableQuery $query, string $where = '', array $params = []): Page
    {
        $table = $query->table;
        [$conditions, $bindings] = $this->conditions($query);
        if (trim($where) !== '') {
            array_unshift($conditions, '(' . $where . ')');
            $bindings = [...array_values($params), ...$bindings];
        }
        $whereSql = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);

        $count = $this->db->selectOne("SELECT COUNT(*) AS total FROM {$table->from()}{$whereSql}", $bindings);
        $total = (int) ($count['total'] ?? 0);

        $rows = [];
        if ($query->offset() < $total) {
            $sql = "SELECT {$table->select()} FROM {$table->from()}{$whereSql} ORDER BY {$this->orderBy($query)}"
                . $this->limit($query->offset(), $query->perPage);
            $rows = $this->db->select($sql, $bindings);
        }

        return new Page($rows, $query->page, $query->perPage, $total);
    }

    /** @return array{0: list<string>, 1: list<int|float|string>} */
    private function conditions(TableQuery $query): array
    {
        $conditions = [];
        $bindings = [];

        // Every word must match at least one searchable column.
        $searchable = $query->table->searchableColumns();
        foreach ($query->search as $word) {
            $any = [];
            foreach ($searchable as $column) {
                $any[] = $column->sql . ' LIKE ?' . self::LIKE_ESCAPE;
                $bindings[] = '%' . self::escapeLike($word) . '%';
            }
            $conditions[] = '(' . implode(' OR ', $any) . ')';
        }

        foreach ($query->filters as $filter) {
            $sql = $filter->column->sql;
            $value = $filter->value;
            switch ($filter->operator) {
                case 'null':
                    $conditions[] = $sql . ($value ? ' IS NULL' : ' IS NOT NULL');
                    break;
                case 'in':
                    /** @var list<int|float|string> $value */
                    $conditions[] = $sql . ' IN (' . implode(', ', array_fill(0, count($value), '?')) . ')';
                    array_push($bindings, ...$value);
                    break;
                case 'contains':
                case 'starts':
                    $conditions[] = $sql . ' LIKE ?' . self::LIKE_ESCAPE;
                    $bindings[] = ($filter->operator === 'contains' ? '%' : '') . self::escapeLike((string) $value) . '%';
                    break;
                default:
                    $conditions[] = $sql . ' ' . match ($filter->operator) {
                        'eq' => '=',
                        'ne' => '<>',
                        'lt' => '<',
                        'lte' => '<=',
                        'gt' => '>',
                        'gte' => '>=',
                        default => throw new LogicException("Unknown operator [{$filter->operator}]."),
                    } . ' ?';
                    /** @var int|float|string $value */
                    $bindings[] = $value;
            }
        }

        return [$conditions, $bindings];
    }

    private function orderBy(TableQuery $query): string
    {
        $parts = [];
        foreach ($query->sort as $sort) {
            $parts[] = $sort->column->sql . ($sort->descending ? ' DESC' : ' ASC');
        }
        $key = $query->table->key();
        $sorted = array_map(static fn (Sort $s) => $s->column->sql, $query->sort);
        if (!in_array($key, $sorted, true)) {
            $parts[] = $key . ' ASC';
        }

        return implode(', ', $parts);
    }

    private function limit(int $offset, int $perPage): string
    {
        return in_array($this->db->driver(), ['sqlsrv', 'dblib'], true)
            ? sprintf(' OFFSET %d ROWS FETCH NEXT %d ROWS ONLY', $offset, $perPage)
            : sprintf(' LIMIT %d OFFSET %d', $perPage, $offset);
    }

    /** LIKE wildcards as literals: %, _ and (MSSQL) [ escaped with \. */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_', '[' => '\\[']);
    }
}
