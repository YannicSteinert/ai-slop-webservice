<?php

declare(strict_types=1);

namespace bapersbw\Auth;

/** In-process {@see RateLimitStore}, for tests (config security.throttle.store = 'memory'). */
final class ArrayRateLimitStore implements RateLimitStore
{
    /** @var array<string, array{attempts: int, window_ends: int}> */
    private array $entries = [];

    public function get(string $id): ?array
    {
        return $this->entries[$id] ?? null;
    }

    public function put(string $id, int $attempts, int $windowEnds): void
    {
        $this->entries[$id] = ['attempts' => $attempts, 'window_ends' => $windowEnds];
    }

    public function delete(string $id): void
    {
        unset($this->entries[$id]);
    }
}
