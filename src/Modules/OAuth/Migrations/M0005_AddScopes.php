<?php

declare(strict_types=1);

namespace bapersbw\Modules\OAuth\Migrations;

use bapersbw\Database\Connection;
use bapersbw\Database\Migration;

/**
 * OAuth2 scopes (RFC 6749 §3.3), so each client (one per front-end app) can
 * only reach the modules it needs:
 *
 *   oauth_clients.allowed_scopes  the scopes the client may be granted;
 *   <token/code tables>.scope     the scopes actually granted.
 *
 * Both are space-delimited, as on the wire ("users documents"). A client with
 * no allowed_scopes (every client created before this migration) is granted
 * nothing: set them with `php bin/console oauth:client:scopes`. A token row
 * with a NULL scope predates this migration and is held to its client's
 * allowed scopes (see TokenStore::validate()).
 */
final class M0005_AddScopes implements Migration
{
    private const TABLES = ['oauth_clients' => 'allowed_scopes', 'oauth_tokens' => 'scope', 'oauth_refresh_tokens' => 'scope', 'oauth_auth_codes' => 'scope'];

    public function up(Connection $db): void
    {
        foreach (self::TABLES as $table => $column) {
            $db->execute($db->driver() === 'sqlite'
                ? "ALTER TABLE {$table} ADD COLUMN {$column} TEXT NULL"
                : "ALTER TABLE {$table} ADD {$column} NVARCHAR(1000) NULL");
        }
    }

    public function down(Connection $db): void
    {
        foreach (self::TABLES as $table => $column) {
            $db->execute("ALTER TABLE {$table} DROP COLUMN {$column}");
        }
    }
}
