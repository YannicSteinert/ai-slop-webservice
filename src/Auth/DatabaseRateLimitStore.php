<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use bapersbw\Database\Connection;

/**
 * {@see RateLimitStore} backed by the `auth_throttle` table (created by the
 * Login module's migration). `key_hash` is the SHA-256 of the limiter key.
 */
final class DatabaseRateLimitStore implements RateLimitStore
{
    private const TABLE = 'auth_throttle';

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function get(string $id): ?array
    {
        $row = $this->db->selectOne(
            'SELECT attempts, window_ends FROM ' . self::TABLE . ' WHERE key_hash = ?',
            [$id],
        );

        return $row === null ? null : [
            'attempts' => (int) $row['attempts'],
            'window_ends' => (int) $row['window_ends'],
        ];
    }

    public function put(string $id, int $attempts, int $windowEnds): void
    {
        $updated = $this->db->execute(
            'UPDATE ' . self::TABLE . ' SET attempts = ?, window_ends = ? WHERE key_hash = ?',
            [$attempts, $windowEnds, $id],
        );

        if ($updated === 0) {
            $this->db->execute(
                'INSERT INTO ' . self::TABLE . ' (key_hash, attempts, window_ends) VALUES (?, ?, ?)',
                [$id, $attempts, $windowEnds],
            );
        }
    }

    public function delete(string $id): void
    {
        $this->db->execute('DELETE FROM ' . self::TABLE . ' WHERE key_hash = ?', [$id]);
    }

    /** Remove entries whose window has ended (called from oauth:purge). */
    public function purgeExpired(): int
    {
        return $this->db->execute('DELETE FROM ' . self::TABLE . ' WHERE window_ends < ?', [time()]);
    }
}
