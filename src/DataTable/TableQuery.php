<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

use bapersbw\Exceptions\ValidationException;
use bapersbw\Http\Request;
use InvalidArgumentException;

/**
 * What a front-end asked of a {@see DataTable}, validated against it:
 *
 *   ?page=2&per_page=50
 *   &sort=-created_at,username             comma-separated, "-" = descending
 *   &search=anna schmidt                   every word must match some searchable column
 *   &filter[status]=active                 = (the default operator, eq)
 *   &filter[status][in]=active,locked      one of
 *   &filter[created_at][gte]=2026-01-01    also lt, lte, gt, ne, contains, starts, null=true|false
 *
 * Anything it doesn't allow (an unknown or non-sortable column, a bad value, an
 * operator the column's type lacks) is a 422 with one message per parameter
 * (`page`, `sort`, `filter.status`, …), not ignored: a front-end bug shows up
 * at once instead of as a silently unfiltered list. Unrelated query
 * parameters are ignored.
 *
 * A handler gets one by declaring a `TableQuery $query` parameter on a route
 * with #[Paginated(SomeTable::class)].
 */
final readonly class TableQuery
{
    public const MAX_SEARCH_LENGTH = 100;
    public const MAX_SEARCH_WORDS = 10;
    public const MAX_IN_VALUES = 100;
    public const MAX_PAGE = 1_000_000;

    /**
     * @param list<Sort>   $sort    without the key tie-breaker
     * @param list<string> $search  words
     * @param list<Filter> $filters
     */
    public function __construct(
        public DataTable $table,
        public int $page = 1,
        public int $perPage = 25,
        public array $sort = [],
        public array $search = [],
        public array $filters = [],
    ) {
    }

    /** @throws ValidationException */
    public static function fromRequest(Request $request, DataTable $table): self
    {
        return self::fromArray($request->query, $table);
    }

    /**
     * @param array<string, mixed> $params query parameters as PHP parses them
     * @throws ValidationException
     */
    public static function fromArray(array $params, DataTable $table): self
    {
        $errors = [];

        $page = self::integer($params['page'] ?? null, 1, 1, self::MAX_PAGE, 'page', $errors);
        $perPage = self::integer($params['per_page'] ?? null, $table->perPage(), 1, $table->maxPerPage(), 'per_page', $errors);
        $sort = self::sort($params['sort'] ?? null, $table, $errors);
        $search = self::search($params['search'] ?? null, $table, $errors);
        $filters = self::filters($params['filter'] ?? null, $table, $errors);

        ValidationException::throwIf($errors);

        return new self($table, $page, $perPage, $sort, $search, $filters);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /** @param array<string, string> $errors */
    private static function integer(mixed $raw, int $default, int $min, int $max, string $name, array &$errors): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        $value = is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) : false;
        if ($value === false) {
            $errors[$name] = "A whole number from $min to $max.";

            return $default;
        }

        return $value;
    }

    /**
     * @param array<string, string> $errors
     * @return list<Sort>
     */
    private static function sort(mixed $raw, DataTable $table, array &$errors): array
    {
        $explicit = $raw !== null && $raw !== '';
        $value = $explicit ? $raw : $table->defaultSort();
        if (!is_string($value)) {
            $errors['sort'] = 'Expected a comma-separated list of columns.';

            return [];
        }
        if ($value === '') {
            return [];
        }

        $sort = [];
        $problems = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            $descending = str_starts_with($part, '-');
            $name = ltrim($part, '-');
            $column = $table->column($name);
            if ($column === null || !$column->sortable) {
                $problems[] = $part === '' ? 'an empty entry' : "\"$name\"";
            } elseif (isset($sort[$name])) {
                $problems[] = "\"$name\" twice";
            } else {
                $sort[$name] = new Sort($column, $descending);
            }
        }
        if ($problems !== []) {
            if (!$explicit) {
                throw new \LogicException($table::class . '::defaultSort() names ' . implode(', ', $problems) . '.');
            }
            $allowed = array_map(static fn (Column $c) => $c->name, $table->sortableColumns());
            $errors['sort'] = 'Cannot sort by ' . implode(', ', $problems) . '. Sortable: '
                . ($allowed === [] ? 'none' : implode(', ', $allowed)) . '.';
        }

        return array_values($sort);
    }

    /**
     * @param array<string, string> $errors
     * @return list<string>
     */
    private static function search(mixed $raw, DataTable $table, array &$errors): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (!is_string($raw) || preg_match('/^.{0,' . self::MAX_SEARCH_LENGTH . '}$/Dsu', $raw) !== 1) {
            $errors['search'] = 'At most ' . self::MAX_SEARCH_LENGTH . ' characters.';

            return [];
        }
        if ($table->searchableColumns() === []) {
            $errors['search'] = 'This list has no search.';

            return [];
        }
        preg_match_all('/\S+/u', $raw, $m);
        $words = array_values(array_unique($m[0]));
        if (count($words) > self::MAX_SEARCH_WORDS) {
            $errors['search'] = 'At most ' . self::MAX_SEARCH_WORDS . ' words.';

            return [];
        }

        return $words;
    }

    /**
     * @param array<string, string> $errors
     * @return list<Filter>
     */
    private static function filters(mixed $raw, DataTable $table, array &$errors): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            $errors['filter'] = 'Expected filter[<column>]=<value>.';

            return [];
        }

        $filters = [];
        foreach ($raw as $name => $conditions) {
            $name = (string) $name;
            $key = 'filter.' . $name;
            $column = $table->column($name);
            if ($column === null || !$column->filterable) {
                $allowed = array_map(static fn (Column $c) => $c->name, $table->filterableColumns());
                $errors[$key] = 'Cannot filter by "' . $name . '". Filterable: ' . ($allowed === [] ? 'none' : implode(', ', $allowed)) . '.';
                continue;
            }

            // filter[status]=active is filter[status][eq]=active.
            if (!is_array($conditions)) {
                $conditions = ['eq' => $conditions];
            }
            if ($conditions === [] || array_is_list($conditions)) {
                $errors[$key] = 'Expected a value or [operator]=value. Operators: ' . implode(', ', $column->operators()) . '.';
                continue;
            }

            foreach ($conditions as $operator => $value) {
                $operator = (string) $operator;
                if (!in_array($operator, $column->operators(), true)) {
                    $errors[$key] = "Unknown operator \"$operator\". Operators: " . implode(', ', $column->operators()) . '.';
                    continue 2;
                }
                try {
                    $filters[] = new Filter($column, $operator, self::filterValue($column, $operator, $value));
                } catch (InvalidArgumentException $e) {
                    $errors[$key] = $e->getMessage();
                    continue 2;
                }
            }
        }

        return $filters;
    }

    /** @return int|float|string|bool|list<int|float|string> */
    private static function filterValue(Column $column, string $operator, mixed $value): int|float|string|bool|array
    {
        if ($operator === 'null') {
            $bool = is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
            if ($bool === null || $value === '') {
                throw new InvalidArgumentException('null: expected true or false.');
            }

            return $bool;
        }

        if ($operator === 'in') {
            $values = is_string($value) ? explode(',', $value) : $value;
            if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > self::MAX_IN_VALUES) {
                throw new InvalidArgumentException('in: 1 to ' . self::MAX_IN_VALUES . ' comma-separated values.');
            }

            return array_values(array_unique(array_map(static fn ($v) => $column->parse($v), $values), SORT_REGULAR));
        }

        $parsed = $column->parse($value);
        if (in_array($operator, ['contains', 'starts'], true) && $parsed === '') {
            throw new InvalidArgumentException("$operator: expected a value.");
        }

        return $parsed;
    }
}
