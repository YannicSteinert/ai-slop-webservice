<?php

declare(strict_types=1);

namespace bapersbw\Modules\Org;

use bapersbw\Attributes\Authorize;
use bapersbw\Attributes\Route;
use bapersbw\Auth\Identity;
use bapersbw\Http\Response;
use bapersbw\PlatformModule;
use bapersbw\Webservice;

/**
 * Organisation module, mounted under "org" — part of the platform (always
 * mounted, no scope needed). Owns the org-tree schema that
 * position-based roles are read from (see Migrations/ and
 * {@see \bapersbw\Auth\OrgTreeRoleResolver}).
 *
 *   GET /org/me   the signed-in user's posting and current roles — what a
 *                 front-end needs to decide which screens and actions to show.
 *                 (The API still enforces every rule itself.)
 */
final class OrgWebservice extends Webservice implements PlatformModule
{
    #[Authorize('authenticated', 'user')]
    #[Route('GET', '/me')]
    public function me(Identity $identity): Response
    {
        return $this->ok([
            'id' => $identity->id,
            'display_name' => $identity->displayName,
            'posting_id' => $identity->attribute('posting_id'),
            'roles' => $identity->roles,
        ]);
    }
}
