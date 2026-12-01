<?php

declare(strict_types=1);

namespace bapersbw\DataTable;

/** One field of a {@see TableQuery}'s sort: "-created_at" = created_at, descending. */
final readonly class Sort
{
    public function __construct(
        public Column $column,
        public bool $descending = false,
    ) {
    }
}
