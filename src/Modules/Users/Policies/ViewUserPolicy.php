<?php

declare(strict_types=1);

namespace bapersbw\Modules\Users\Policies;

use bapersbw\Auth\Identity;
use bapersbw\Http\Request;
use bapersbw\Modules\Users\UsersRepository;
use bapersbw\Policy\PolicyInterface;
use bapersbw\Routing\RouteMatch;

/**
 * "users.view": a user may see their own record; holders of the users.admin
 * role (from their posting in the org tree) may see anyone's.
 *
 * An example of a per-object check (BSI CON.10.A2): the role alone is not
 * enough for /users/{id}, the policy also looks at *which* user is addressed.
 * Policies are autowired, so it can use the module's repository.
 */
final class ViewUserPolicy implements PolicyInterface
{
    public function __construct(
        private readonly UsersRepository $users,
    ) {
    }

    public function authorize(Request $request, array $arguments): bool
    {
        $identity = $request->attribute('identity');
        if (!$identity instanceof Identity || $identity->type !== Identity::TYPE_USER) {
            return false;
        }
        if ($identity->hasRole('users.admin')) {
            return true;
        }

        $route = $request->attribute('route');
        $id = $route instanceof RouteMatch ? ($route->parameters['id'] ?? null) : null;
        if ($id === null || filter_var($id, FILTER_VALIDATE_INT) === false) {
            return false;
        }

        return $this->users->get((int) $id)?->username === $identity->id;
    }
}
