<?php

declare(strict_types=1);

namespace bapersbw\Modules\Users;

use bapersbw\Database\Repository;

/**
 * Data access for the users module: all of its SQL lives here, and it hands
 * out typed {@see User} entities. Autowired from the
 * {@see \bapersbw\Database\Connection}, so a webservice or policy can simply
 * declare it in its constructor:
 *
 *   public function __construct(private UsersRepository $users) {}
 */
final class UsersRepository extends Repository
{
    protected function table(): string
    {
        return 'users';
    }

    public function get(int $id): ?User
    {
        return $this->one(User::class, $this->find($id));
    }

    /** @return list<User> */
    public function list(): array
    {
        return $this->many(User::class, $this->db->select('SELECT * FROM users ORDER BY username'));
    }

    public function findByUsername(string $username): ?User
    {
        return $this->one(User::class, $this->where(['username' => $username])[0] ?? null);
    }

    public function add(string $username, ?string $displayName = null, ?string $email = null): User
    {
        $id = $this->create(['username' => $username, 'display_name' => $displayName, 'email' => $email]);

        return $this->get((int) $id) ?? throw new \RuntimeException('Inserted user not found.');
    }
}
