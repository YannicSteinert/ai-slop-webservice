<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use bapersbw\Database\Connection;

/**
 * Fixed-window limiter for failed authentication attempts (BSI CON.10.A1/A6,
 * APP.3.1.A1/A7), stored in the `auth_throttle` table so the counters are
 * shared across PHP processes and servers.
 *
 * Limits are configured per scope and key kind, e.g.
 *
 *   'login' => ['user' => ['max_attempts' => 5, 'decay' => 900],
 *               'ip'   => ['max_attempts' => 20, 'decay' => 900]]
 *
 * so an account locks after 5 failures in 15 minutes, and one address after 20
 * (whatever accounts it tries). Only failures are counted, so legitimate
 * clients are never slowed down; a successful login clears the account key.
 * Keys are stored as SHA-256 hashes, never as user names or IPs.
 */
final class RateLimiter
{
    private const TABLE = 'auth_throttle';

    /** @param array<string, array<string, array{max_attempts?: int, decay?: int}>> $limits */
    public function __construct(
        private readonly Connection $db,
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
            $entry = $this->entry($id);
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
            $entry = $this->entry($id);

            if ($entry === null) {
                $this->db->execute(
                    'INSERT INTO ' . self::TABLE . ' (key_hash, attempts, window_ends) VALUES (?, 1, ?)',
                    [$id, time() + $decay],
                );
            } elseif ($entry['window_ends'] <= time()) {
                $this->db->execute(
                    'UPDATE ' . self::TABLE . ' SET attempts = 1, window_ends = ? WHERE key_hash = ?',
                    [time() + $decay, $id],
                );
            } else {
                $this->db->execute('UPDATE ' . self::TABLE . ' SET attempts = attempts + 1 WHERE key_hash = ?', [$id]);
            }
        }
    }

    /** Forget the failures of one key (e.g. the account, after it logged in). */
    public function clear(string $scope, string $kind, string $value): void
    {
        $this->db->execute('DELETE FROM ' . self::TABLE . ' WHERE key_hash = ?', [$this->id($scope, $kind, $value)]);
    }

    /** Remove entries whose window has ended (called from oauth:purge). */
    public function purgeExpired(): int
    {
        return $this->db->execute('DELETE FROM ' . self::TABLE . ' WHERE window_ends < ?', [time()]);
    }

    /** @return array{attempts: int, window_ends: int}|null */
    private function entry(string $id): ?array
    {
        $row = $this->db->selectOne('SELECT attempts, window_ends FROM ' . self::TABLE . ' WHERE key_hash = ?', [$id]);

        return $row === null ? null : ['attempts' => (int) $row['attempts'], 'window_ends' => (int) $row['window_ends']];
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

    private function id(string $scope, string $kind, string $value): string
    {
        return hash('sha256', $scope . '|' . $kind . '|' . strtolower($value));
    }
}
