<?php

declare(strict_types=1);

namespace bapersbw\Modules\Users;

use bapersbw\Database\Repository;

/**
 * Data access for the users module. Autowired from the {@see \bapersbw\Database\Connection},
 * so a webservice can simply declare it in its constructor:
 *
 *   public function __construct(private UsersRepository $users) {}
 */
final class UsersRepository extends Repository
{
    protected function table(): string
    {
        return 'users';
    }

    /** @return array<string, mixed>|null */
    public function findByUsername(string $username): ?array
    {
        return $this->where(['username' => $username])[0] ?? null;
    }

    /**
     * Roles effective on a posting: direct assignments, plus inheritable ones
     * granted on any unit above it in the org tree.
     *
     * @return list<string> role names
     */
    public function rolesForPosting(string $postingId): array
    {
        $rows = $this->db->select(
            'WITH up AS (
                SELECT node_id, parent_node_id, 0 AS distance
                FROM dbo.org_tree
                WHERE node_id = CONCAT(\'P:\', ?)

                UNION ALL

                SELECT p.node_id, p.parent_node_id, u.distance + 1
                FROM dbo.org_tree p
                JOIN up u ON p.node_id = u.parent_node_id
            )
            SELECT roles.name AS role_name
            FROM up u
            JOIN dbo.role_assignments ra ON ra.node_id = u.node_id
            JOIN roles ON ra.role_id = roles.id
            WHERE u.distance = 0
               OR ra.inherits = 1
            ORDER BY u.distance, ra.role_id',
            [$postingId],
        );

        return array_values(array_unique(array_column($rows, 'role_name')));
    }
}
