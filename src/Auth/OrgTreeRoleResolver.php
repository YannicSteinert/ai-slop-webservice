<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use bapersbw\Database\Connection;

/**
 * Position-based roles: a user's roles follow from where they sit in the
 * organisation, not from the login provider.
 *
 * The external IdP (SAML/LDAP) only says *who* someone is and *which posting*
 * (Dienstposten) they hold, as an attribute (config roles.posting_attribute).
 * Roles are assigned to nodes of the org tree — a posting, or any unit above
 * it — and are looked up here on every request:
 *
 *   - roles assigned directly to the posting's node apply;
 *   - roles assigned to a unit above it apply when marked `inherits`.
 *
 * Posting nodes are keyed "P:<posting id>" in the org tree.
 *
 * With `source => 'org_tree'` (the default) a user without a posting has no
 * roles at all — fail closed, the IdP cannot hand out roles. `'provider'` keeps
 * the provider's roles for such users (development, or a service with no org
 * structure). Clients (OAuth client_credentials) always keep their own.
 *
 * @see config/config.php → roles
 * @see \bapersbw\Modules\Org\Migrations\M0001_CreateOrgTables
 */
final class OrgTreeRoleResolver implements RoleResolverInterface
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly Connection $db,
        private readonly array $config = [],
    ) {
    }

    public function rolesFor(Identity $identity): ?array
    {
        if ($identity->type !== Identity::TYPE_USER) {
            return null;
        }

        $postingId = $identity->attribute((string) ($this->config['posting_attribute'] ?? 'posting_id'));
        if (is_string($postingId) && $postingId !== '') {
            return $this->rolesForPosting($postingId);
        }

        return ($this->config['source'] ?? 'org_tree') === 'provider' ? null : [];
    }

    /**
     * Roles effective on a posting: direct assignments, plus inheritable ones
     * granted on any unit above it in the org tree.
     *
     * @return list<string> role names
     */
    public function rolesForPosting(string $postingId): array
    {
        // Defaults match the Org module's migration: schema dbo on MSSQL, none
        // on sqlite. Override per table in config roles.tables.
        $sqlite = $this->db->driver() === 'sqlite';
        $schema = $sqlite ? '' : 'dbo.';
        $tables = (array) ($this->config['tables'] ?? []);
        $tree = $this->table((string) ($tables['org_tree'] ?? $schema . 'org_tree'));
        $assignments = $this->table((string) ($tables['role_assignments'] ?? $schema . 'role_assignments'));
        $roles = $this->table((string) ($tables['roles'] ?? $schema . 'roles'));

        // MSSQL has no "||"; sqlite before 3.44 has no CONCAT().
        $postingNode = $sqlite ? "'P:' || ?" : "CONCAT('P:', ?)";

        $rows = $this->db->select(
            "WITH up AS (
                SELECT node_id, parent_node_id, 0 AS distance
                FROM {$tree}
                WHERE node_id = {$postingNode}

                UNION ALL

                SELECT p.node_id, p.parent_node_id, u.distance + 1
                FROM {$tree} p
                JOIN up u ON p.node_id = u.parent_node_id
            )
            SELECT r.name AS role_name
            FROM up u
            JOIN {$assignments} ra ON ra.node_id = u.node_id
            JOIN {$roles} r ON ra.role_id = r.id
            WHERE u.distance = 0
               OR ra.inherits = 1
            ORDER BY u.distance, ra.role_id",
            [$postingId],
        );

        return array_values(array_unique(array_map('strval', array_column($rows, 'role_name'))));
    }

    /** A (schema-qualified) table name from config; never request data. */
    private function table(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid table name [$name] in config roles.tables.");
        }

        return $name;
    }
}
