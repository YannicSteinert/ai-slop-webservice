<?php

declare(strict_types=1);

namespace bapersbw\Auth;

/**
 * Fixed-window limiter for failed authentication attempts (BSI CON.10.A1/A6,
 * APP.3.1.A1/A7).
 *
 * Limits are configured per scope and key kind, e.g.
 *
 *   'login' => ['user' => ['max_attempts' => 5, 'decay' => 900],
 *               'ip'   => ['max_attempts' => 20, 'decay' => 900]]
 *
 * so an account locks after 5 failures in 15 minutes, and one address after 20
 * (whatever accounts it tries). Only failures are counted, so legitimate
 * clients are never slowed down; a successful login clears the account key.
 */
final class RateLimiter
{
    /** @param array<string, array<string, array{max_attempts?: int, decay?: int}>> $limits */
    public function __construct(
        private readonly RateLimitStore $store,
        private readonly array $limits = [],
    ) {
    }

    /**
     * Seconds until every key may try again, or 0 when none is locked.
     *
     * @param array<string, string> $keys kind => value, e.g. ['user' => 'alice', 'ip' => '10.0.0.1']
     */
    public function availableIn(string $scope, array $keys): int
    {
        $wait = 0;

        foreach ($this->configured($scope, $keys) as [$id, $max]) {
            $entry = $this->store->get($id);
            if ($entry !== null && $entry['window_ends'] > time() && $entry['attempts'] >= $max) {
                $wait = max($wait, $entry['window_ends'] - time());
            }
        }

        return $wait;
    }

    /**
     * Record a failed attempt against every key.
     *
     * @param array<string, string> $keys
     */
    public function hit(string $scope, array $keys): void
    {
        foreach ($this->configured($scope, $keys) as [$id, , $decay]) {
            $entry = $this->store->get($id);

            if ($entry === null || $entry['window_ends'] <= time()) {
                $this->store->put($id, 1, time() + $decay);
            } else {
                $this->store->put($id, $entry['attempts'] + 1, $entry['window_ends']);
            }
        }
    }

    /** Forget the failures of one key (e.g. the account, after it logged in). */
    public function clear(string $scope, string $kind, string $value): void
    {
        $this->store->delete($this->id($scope, $kind, $value));
    }

    /**
     * @param array<string, string> $keys
     * @return list<array{0: string, 1: int, 2: int}> [store id, max attempts, decay]
     */
    private function configured(string $scope, array $keys): array
    {
        $result = [];

        foreach ($keys as $kind => $value) {
            $limit = $this->limits[$scope][$kind] ?? null;
            if ($limit === null || $value === '') {
                continue;
            }

            $result[] = [
                $this->id($scope, $kind, $value),
                max(1, (int) ($limit['max_attempts'] ?? 5)),
                max(1, (int) ($limit['decay'] ?? 900)),
            ];
        }

        return $result;
    }

    /** Keys carry user names / IPs; only their hash is stored. */
    private function id(string $scope, string $kind, string $value): string
    {
        return hash('sha256', $scope . '|' . $kind . '|' . strtolower($value));
    }
}
