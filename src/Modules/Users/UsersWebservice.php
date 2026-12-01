<?php

declare(strict_types=1);

namespace bapersbw\Modules\Users;

use bapersbw\Attributes\Authorize;
use bapersbw\Attributes\Body;
use bapersbw\Attributes\Paginated;
use bapersbw\Attributes\Returns;
use bapersbw\Attributes\Route;
use bapersbw\DataTable\Page;
use bapersbw\DataTable\TableQuery;
use bapersbw\Exceptions\HttpException;
use bapersbw\Exceptions\ValidationException;
use bapersbw\Http\Response;
use bapersbw\Modules\Users\Policies\ViewUserPolicy;
use bapersbw\Policy\ProvidesPolicies;
use bapersbw\Webservice;

/**
 * Reference module — copy its shape for new modules. Mounted under "users" in
 * config/modules.php, so every route below is relative to /users.
 *
 *   GET  /users        list users (paged)         role users.admin
 *   GET  /users/me     the caller's own record    any signed-in user
 *   GET  /users/{id}   one user                   users.view (self or admin)
 *   POST /users        create a user              role users.admin
 *
 * Each class has one job:
 *   UsersWebservice   HTTP: read input, validate, call the repository, respond
 *   UsersRepository   SQL, returning typed User entities
 *   UsersTable        what GET /users may be sorted, searched, filtered by
 *   User              the data (readonly)
 *   CreateUserInput   the POST body, for the OpenAPI spec (#[Body])
 *   Policies/         who may do what, registered via policies() below
 *   Migrations/       the schema
 */
final class UsersWebservice extends Webservice implements ProvidesPolicies
{
    public function __construct(
        private readonly UsersRepository $users,
    ) {
    }

    public static function policies(): array
    {
        return ['users.view' => ViewUserPolicy::class];
    }

    /**
     * List users, a page at a time.
     *
     * @return Page<User>
     */
    #[Authorize('authenticated', 'user', 'users.admin')]
    #[Paginated(UsersTable::class)]
    #[Route('GET', '/')]
    public function index(TableQuery $query): Page
    {
        return $this->users->page($query);
    }

    #[Authorize('authenticated', 'user')]
    #[Route('GET', '/me')]
    public function me(): User
    {
        return $this->users->findByUsername((string) $this->identity()?->id)
            ?? throw new HttpException(404, 'No user record for this account.');
    }

    #[Authorize('users.view')]
    #[Route('GET', '/{id:\d+}')]
    public function show(int $id): User
    {
        return $this->users->get($id) ?? throw new HttpException(404, 'User not found.');
    }

    #[Authorize('authenticated', 'user', 'users.admin')]
    #[Body(CreateUserInput::class)]
    #[Returns(User::class, 201)]
    #[Route('POST', '/')]
    public function store(): Response
    {
        $username = trim((string) $this->request->input('username', ''));
        $displayName = trim((string) $this->request->input('display_name', '')) ?: null;
        $email = trim((string) $this->request->input('email', '')) ?: null;

        $errors = [];
        if (preg_match('/^.{1,100}$/Du', $username) !== 1) { // 1–100 characters (UTF-8)
            $errors['username'] = 'Required, at most 100 characters.';
        } elseif ($this->users->findByUsername($username) !== null) {
            $errors['username'] = 'Already taken.';
        }
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Not a valid e-mail address.';
        }
        ValidationException::throwIf($errors);

        return $this->created($this->users->add($username, $displayName, $email));
    }
}
