<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

/**
 * One page of a list, returned from a handler as
 *
 *   {"items": [...], "page": 2, "per_page": 25, "total": 312, "total_pages": 13}
 *
 * Declare the item type in the handler's docblock (`@return Page<User>`) so
 * the OpenAPI document types `items`.
 *
 * @template T
 */
final readonly class Page
{
    /** @param list<T> $items */
    public function __construct(
        public array $items,
        public int $page,
        public int $perPage,
        public int $total,
    ) {
        $this->totalPages = $perPage > 0 ? intdiv($total + $perPage - 1, $perPage) : 0;
    }

    // Declared after the constructor: the JSON lists it after `total`.
    public int $totalPages;

    /**
     * The same page with every item converted, e.g. rows to entities or
     * entities to a response shape.
     *
     * @template U
     * @param callable(T): U $map
     * @return Page<U>
     */
    public function map(callable $map): self
    {
        return new self(array_map($map, $this->items), $this->page, $this->perPage, $this->total);
    }
}
