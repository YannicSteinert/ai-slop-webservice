<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

/**
 * One condition of a {@see TableQuery}: `filter[status]=active` is
 * (status, eq, 'active'), `filter[created_at][gte]=2026-01-01` is
 * (created_at, gte, '2026-01-01 00:00:00'). The value is already parsed for its
 * column: a list for "in", a bool for "null".
 */
final readonly class Filter
{
    /** @param int|float|string|bool|list<int|float|string> $value */
    public function __construct(
        public Column $column,
        public string $operator,
        public int|float|string|bool|array $value,
    ) {
    }
}
