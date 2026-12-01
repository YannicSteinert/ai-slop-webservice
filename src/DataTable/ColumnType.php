<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

/**
 * The type of a {@see Column}: decides how filter values are parsed and which
 * filter operators the column offers.
 */
enum ColumnType: string
{
    case String = 'string';
    case Int = 'int';
    case Float = 'float';
    case Bool = 'bool';
    /** A calendar date, "2026-12-01". */
    case Date = 'date';
    /** A point in time, "2026-12-01T09:30:00+01:00" (or just a date: midnight). */
    case DateTime = 'datetime';
    /** One of the values of a backed enum. */
    case Enum = 'enum';

    /** @return list<string> the filter operators, "eq" first */
    public function operators(): array
    {
        return match ($this) {
            self::String => ['eq', 'ne', 'in', 'contains', 'starts', 'null'],
            self::Int, self::Float, self::Date, self::DateTime => ['eq', 'ne', 'in', 'lt', 'lte', 'gt', 'gte', 'null'],
            self::Bool => ['eq', 'null'],
            self::Enum => ['eq', 'ne', 'in', 'null'],
        };
    }
}
