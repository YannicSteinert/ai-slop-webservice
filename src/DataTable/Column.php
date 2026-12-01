<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

use BackedEnum;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

/**
 * One column of a {@see DataTable}: the name the front-end uses (in `sort`,
 * `filter[...]` and the JSON), the SQL it stands for, its type, and what may be
 * done with it. Nothing is allowed unless switched on:
 *
 *   Column::string('username')->sortable()->searchable()->filterable()
 *   Column::dateTime('created_at')->sortable()->filterable()
 *   Column::enum('status', UserStatus::class)->filterable()
 *   Column::string('org_name', 'o.name')->sortable()     // SQL differs from the name
 *
 * The SQL expression is written by the developer and never comes from the
 * request; the request only picks columns by name from this whitelist.
 */
final readonly class Column
{
    /** @param class-string<BackedEnum>|null $enum */
    private function __construct(
        public string $name,
        public ColumnType $type,
        public string $sql,
        public bool $sortable = false,
        public bool $searchable = false,
        public bool $filterable = false,
        public ?string $enum = null,
        public string $description = '',
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new LogicException("Column name [$name] must be snake_case.");
        }
        if ($searchable && !in_array($type, [ColumnType::String, ColumnType::Enum], true)) {
            throw new LogicException("Column [$name]: only string columns are searchable; filter the others.");
        }
    }

    /** @param string|null $sql the SQL expression; defaults to the name */
    public static function string(string $name, ?string $sql = null): self
    {
        return new self($name, ColumnType::String, $sql ?? $name);
    }

    public static function int(string $name, ?string $sql = null): self
    {
        return new self($name, ColumnType::Int, $sql ?? $name);
    }

    public static function float(string $name, ?string $sql = null): self
    {
        return new self($name, ColumnType::Float, $sql ?? $name);
    }

    /** Stored as 0/1 (MSSQL BIT, sqlite INTEGER). */
    public static function bool(string $name, ?string $sql = null): self
    {
        return new self($name, ColumnType::Bool, $sql ?? $name);
    }

    public static function date(string $name, ?string $sql = null): self
    {
        return new self($name, ColumnType::Date, $sql ?? $name);
    }

    public static function dateTime(string $name, ?string $sql = null): self
    {
        return new self($name, ColumnType::DateTime, $sql ?? $name);
    }

    /** @param class-string<BackedEnum> $enum */
    public static function enum(string $name, string $enum, ?string $sql = null): self
    {
        if (!is_subclass_of($enum, BackedEnum::class)) {
            throw new LogicException("Column [$name]: [$enum] is not a backed enum.");
        }

        return new self($name, ColumnType::Enum, $sql ?? $name, enum: $enum);
    }

    /** May be used in `sort`. */
    public function sortable(bool $on = true): self
    {
        return $this->with(['sortable' => $on]);
    }

    /** Matched by `search` (contains). String and enum columns only. */
    public function searchable(bool $on = true): self
    {
        return $this->with(['searchable' => $on]);
    }

    /** May be used in `filter[name]`. */
    public function filterable(bool $on = true): self
    {
        return $this->with(['filterable' => $on]);
    }

    /** Shown in the OpenAPI description of the filter. */
    public function describedAs(string $description): self
    {
        return $this->with(['description' => $description]);
    }

    /** @return list<string> */
    public function operators(): array
    {
        return $this->type->operators();
    }

    /** @return list<string|int> the allowed values of an enum column */
    public function enumValues(): array
    {
        return $this->enum === null ? [] : array_map(static fn (BackedEnum $case) => $case->value, $this->enum::cases());
    }

    /**
     * A filter value from the query string, parsed to what is bound to the SQL
     * parameter.
     *
     * @throws InvalidArgumentException with a message for the front-end
     */
    public function parse(mixed $raw): int|float|string
    {
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            throw new InvalidArgumentException('Expected a single value.');
        }
        $value = trim((string) $raw);

        switch ($this->type) {
            case ColumnType::String:
                if (preg_match('/^.{1,200}$/Dsu', $value) !== 1) {
                    throw new InvalidArgumentException('1 to 200 characters.');
                }

                return $value;

            case ColumnType::Int:
                $int = filter_var($value, FILTER_VALIDATE_INT);
                if ($int === false) {
                    throw new InvalidArgumentException('Expected a whole number.');
                }

                return $int;

            case ColumnType::Float:
                $float = filter_var($value, FILTER_VALIDATE_FLOAT);
                if ($float === false || !is_finite($float)) {
                    throw new InvalidArgumentException('Expected a number.');
                }

                return $float;

            case ColumnType::Bool:
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null || $value === '') {
                    throw new InvalidArgumentException('Expected true or false.');
                }

                return $bool ? 1 : 0;

            case ColumnType::Date:
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw new InvalidArgumentException('Expected a date, YYYY-MM-DD.');
                }

                return $value;

            case ColumnType::DateTime:
                return self::parseDateTime($value);

            case ColumnType::Enum:
                foreach ($this->enumValues() as $allowed) {
                    if ((string) $allowed === $value) {
                        return $allowed;
                    }
                }
                throw new InvalidArgumentException('One of: ' . implode(', ', $this->enumValues()) . '.');
        }
    }

    /**
     * An ISO 8601 date or date-time, as the database's "Y-m-d H:i:s" in the
     * application's time zone: the zone the API's dates are read and printed
     * in, so a value copied from a response filters on exactly that value.
     */
    private static function parseDateTime(string $value): string
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/D';
        if (preg_match($pattern, $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Expected an ISO 8601 date-time, e.g. 2026-12-01T09:30:00+01:00.');
        }
        try {
            $parsed = new DateTimeImmutable($value);
        } catch (\Exception) {
            throw new InvalidArgumentException('Expected an ISO 8601 date-time, e.g. 2026-12-01T09:30:00+01:00.');
        }

        return $parsed->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
