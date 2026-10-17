<?php

declare(strict_types=1);

namespace bapersbw\Modules\Login\Migrations;

use bapersbw\Database\Connection;
use bapersbw\Database\Migration;

/**
 * Failed-attempt counters for login and the OAuth token endpoint (see
 * {@see \bapersbw\Auth\RateLimiter}). `key_hash` is the SHA-256 of the limiter
 * key, so no user names or IPs are stored in clear; `window_ends` is a unix
 * timestamp.
 */
final class M0001_CreateAuthThrottleTable implements Migration
{
    public function up(Connection $db): void
    {
        $db->execute(match ($db->driver()) {
            'sqlite' => <<<'SQL'
                CREATE TABLE auth_throttle (
                    key_hash TEXT NOT NULL PRIMARY KEY,
                    attempts INTEGER NOT NULL,
                    window_ends INTEGER NOT NULL
                )
                SQL,
            default => <<<'SQL'
                CREATE TABLE auth_throttle (
                    key_hash CHAR(64) NOT NULL PRIMARY KEY,
                    attempts INT NOT NULL,
                    window_ends BIGINT NOT NULL
                )
                SQL,
        });
    }

    public function down(Connection $db): void
    {
        $db->execute(match ($db->driver()) {
            'sqlite' => 'DROP TABLE IF EXISTS auth_throttle',
            default => "IF OBJECT_ID('auth_throttle', 'U') IS NOT NULL DROP TABLE auth_throttle",
        });
    }
}
