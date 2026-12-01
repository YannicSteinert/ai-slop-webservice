<?php

declare(strict_types=1);

namespace bapersbw\Attributes;

use Attribute;

/**
 * Makes a GET route a paged list of a {@see \bapersbw\DataTable\DataTable}:
 * the query string (page, per_page, sort, search, filter[...]) is validated
 * against the table and handed to the handler as a TableQuery (422 when
 * invalid), and the OpenAPI document lists those parameters.
 *
 *   // docblock: @return Page<User>
 *   #[Paginated(UsersTable::class)]
 *   #[Route('GET', '/')]
 *   public function index(TableQuery $query): Page
 *   {
 *       return $this->users->page($query);
 *   }
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Paginated
{
    /** @param class-string<\bapersbw\DataTable\DataTable> $table */
    public function __construct(
        public readonly string $table,
    ) {
    }
}
