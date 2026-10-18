<?php

declare(strict_types=1);

namespace bapersbw\Modules\OAuth\Migrations;

use bapersbw\Database\Connection;
use bapersbw\Database\Migration;

/**
 * Token families, for replay detection (RFC 9700 §4.14, §4.5):
 *
 *   family_id  every access and refresh token descended from one login
 *              (authorization code) shares it;
 *   used_at    a refresh token / code is marked used instead of deleted, so a
 *              second use is recognised — it means the token leaked, and the
 *              whole family is revoked.
 *
 * Revoking one token on logout also ends the family.
 */
final class M0004_AddTokenFamilies implements Migration
{
    public function up(Connection $db): void
    {
        if ($db->driver() === 'sqlite') {
            foreach (['oauth_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes'] as $table) {
                $db->execute("ALTER TABLE {$table} ADD COLUMN family_id TEXT NULL");
                $db->execute("CREATE INDEX ix_{$table}_family ON {$table} (family_id)");
            }
            $db->execute('ALTER TABLE oauth_refresh_tokens ADD COLUMN used_at INTEGER NULL');
            $db->execute('ALTER TABLE oauth_auth_codes ADD COLUMN used_at INTEGER NULL');

            return;
        }

        foreach (['oauth_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes'] as $table) {
            $db->execute("ALTER TABLE {$table} ADD family_id CHAR(32) NULL");
            $db->execute("CREATE INDEX ix_{$table}_family ON {$table} (family_id)");
        }
        $db->execute('ALTER TABLE oauth_refresh_tokens ADD used_at BIGINT NULL');
        $db->execute('ALTER TABLE oauth_auth_codes ADD used_at BIGINT NULL');
    }

    public function down(Connection $db): void
    {
        $sqlite = $db->driver() === 'sqlite';

        foreach (['oauth_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes'] as $table) {
            $db->execute($sqlite ? "DROP INDEX IF EXISTS ix_{$table}_family" : "DROP INDEX ix_{$table}_family ON {$table}");
            $db->execute("ALTER TABLE {$table} DROP COLUMN family_id");
        }
        $db->execute('ALTER TABLE oauth_refresh_tokens DROP COLUMN used_at');
        $db->execute('ALTER TABLE oauth_auth_codes DROP COLUMN used_at');
    }
}
