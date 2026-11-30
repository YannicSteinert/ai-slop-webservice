<?php

declare(strict_types=1);

namespace bapersbw\Attributes;

use Attribute;

/**
 * Documents a route's request body for the OpenAPI spec
 * (`php bin/console openapi:generate`). Handlers read their input themselves,
 * so the generator can't see it; this names a class describing it.
 *
 * The class is a plain `final readonly class` like an entity: its public
 * properties are the fields (snake_case in JSON), and a field is required
 * unless its constructor parameter has a default.
 *
 *   final readonly class CreateRoleInput
 *   {
 *       public function __construct(
 *           public string $name,
 *           public ?string $clientId = null,   // optional
 *       ) {}
 *   }
 *
 *   #[Body(CreateRoleInput::class)]
 *   #[Route('POST', '/')]
 *   public function store(): Response { ... }
 *
 * Documentation only: it doesn't validate or bind anything at runtime.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Body
{
    /** @param class-string $class */
    public function __construct(
        public readonly string $class,
        public readonly string $description = '',
        public readonly string $contentType = 'application/json',
    ) {
    }
}
