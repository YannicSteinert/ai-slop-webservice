<?php

declare(strict_types=1);

namespace bapersbw\Modules\Users;

/**
 * The body of POST /users, for the OpenAPI spec (see #[Body] on
 * {@see UsersWebservice::store()}). A field is required unless it has a default.
 */
final readonly class CreateUserInput
{
    public function __construct(
        /** At most 100 characters, unique. */
        public string $username,
        public ?string $displayName = null,
        public ?string $email = null,
    ) {
    }
}
