<?php

declare(strict_types=1);

namespace bapersbw\Auth;

/**
 * Persistence for {@see RateLimiter}. The database store is shared across PHP
 * processes and servers (production); the array store lives for one process
 * (tests).
 */
interface RateLimitStore
{
    /** @return array{attempts: int, window_ends: int}|null */
    public function get(string $id): ?array;

    public function put(string $id, int $attempts, int $windowEnds): void;

    public function delete(string $id): void;
}
