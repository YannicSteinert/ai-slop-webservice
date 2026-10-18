<?php

declare(strict_types=1);

namespace bapersbw\Modules\Users;

use DateTimeImmutable;

/**
 * A row of the users table as a typed, read-only entity. Data only: loading
 * and saving is {@see UsersRepository}'s job, HTTP is {@see UsersWebservice}'s.
 *
 * Returned from a handler it is serialised as JSON by its public fields.
 */
final readonly class User
{
    public function __construct(
        public int $id,
        public string $username,
        public ?string $displayName,
        public ?string $email,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
