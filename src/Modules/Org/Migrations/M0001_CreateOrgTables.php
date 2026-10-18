<?php

declare(strict_types=1);

namespace bapersbw\Modules\Org\Migrations;

use bapersbw\Database\Connection;
use bapersbw\Database\Migration;

/**
 * The organisation structure that roles are derived from (see
 * {@see \bapersbw\Auth\OrgTreeRoleResolver}):
 *
 *   org_tree          node_id (units, and postings as "P:<id>"), parent_node_id
 *   roles             id, name
 *   role_assignments  node_id, role_id, inherits (1 = applies to the subtree)
 *
 * In production these tables are usually filled by the HR / IAM sync and may
 * already exist: on MSSQL they are only created when missing (in schema dbo),
 * and rolling back leaves them alone — the data is not this app's to drop.
 * On sqlite (development, tests) they are created and dropped normally.
 */
final class M0001_CreateOrgTables implements Migration
{
    public function up(Connection $db): void
    {
        if ($db->driver() === 'sqlite') {
            $db->execute('CREATE TABLE org_tree (
                node_id TEXT PRIMARY KEY,
                parent_node_id TEXT NULL REFERENCES org_tree(node_id),
                name TEXT NULL
            )');
            $db->execute('CREATE INDEX ix_org_tree_parent ON org_tree (parent_node_id)');
            $db->execute('CREATE TABLE roles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE
            )');
            $db->execute('CREATE TABLE role_assignments (
                node_id TEXT NOT NULL REFERENCES org_tree(node_id),
                role_id INTEGER NOT NULL REFERENCES roles(id),
                inherits INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (node_id, role_id)
            )');

            return;
        }

        $db->execute("IF OBJECT_ID('dbo.org_tree', 'U') IS NULL
            CREATE TABLE dbo.org_tree (
                node_id NVARCHAR(100) NOT NULL PRIMARY KEY,
                parent_node_id NVARCHAR(100) NULL REFERENCES dbo.org_tree(node_id),
                name NVARCHAR(400) NULL,
                INDEX ix_org_tree_parent (parent_node_id)
            )");
        $db->execute("IF OBJECT_ID('dbo.roles', 'U') IS NULL
            CREATE TABLE dbo.roles (
                id INT IDENTITY(1,1) PRIMARY KEY,
                name NVARCHAR(200) NOT NULL UNIQUE
            )");
        $db->execute("IF OBJECT_ID('dbo.role_assignments', 'U') IS NULL
            CREATE TABLE dbo.role_assignments (
                node_id NVARCHAR(100) NOT NULL REFERENCES dbo.org_tree(node_id),
                role_id INT NOT NULL REFERENCES dbo.roles(id),
                inherits BIT NOT NULL DEFAULT 0,
                PRIMARY KEY (node_id, role_id)
            )");
    }

    public function down(Connection $db): void
    {
        if ($db->driver() !== 'sqlite') {
            return; // see the class comment: production org data is not ours to drop
        }

        $db->execute('DROP TABLE IF EXISTS role_assignments');
        $db->execute('DROP TABLE IF EXISTS roles');
        $db->execute('DROP TABLE IF EXISTS org_tree');
    }
}
