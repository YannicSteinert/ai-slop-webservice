<?php

declare(strict_types=1);

namespace bapersbw\Attributes;

use Attribute;

/**
 * Documents a route's response for the OpenAPI spec
 * (`php bin/console openapi:generate`) where the handler's return type can't
 * say it: a handler returning `Response`, or a status other than 200.
 *
 *   #[Returns(User::class, 201)]                  // $this->created($user)
 *   #[Returns(RoleListItem::class, list: true)]   // a JSON array of them
 *   #[Returns(null, 204)]                         // no body
 *
 * Repeatable for routes with several success responses. Without it the
 * generator uses the return type (and an `@return list<X>` docblock).
 * Error responses (401, 403, 404, 422, …) are added automatically.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Returns
{
    /** @param class-string|null $class null = no body */
    public function __construct(
        public readonly ?string $class = null,
        public readonly int $status = 200,
        public readonly bool $list = false,
        public readonly string $description = '',
        public readonly string $contentType = 'application/json',
    ) {
    }
}
