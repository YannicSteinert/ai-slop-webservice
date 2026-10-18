<?php

declare(strict_types=1);

namespace bapersbw\Auth;

/**
 * Decides a caller's current roles. The kernel calls it on every request that
 * carries a bearer token, so a withdrawn role takes effect at once instead of
 * when the token expires (BSI CON.10.A2).
 *
 * Return the roles to use, or null to keep the roles the identity carries
 * (e.g. an OAuth client, whose roles are not managed here).
 *
 * The default is {@see OrgTreeRoleResolver}; bind another implementation in
 * the container to source roles elsewhere (e.g. an IAM REST API).
 */
interface RoleResolverInterface
{
    /** @return list<string>|null */
    public function rolesFor(Identity $identity): ?array;
}
