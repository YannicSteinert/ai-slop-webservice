<?php

declare(strict_types=1);

namespace bapersbw\Modules\Users;

use bapersbw\DataTable\Column;
use bapersbw\DataTable\DataTable;

/**
 * The user list behind GET /users: what a front-end may sort, search and
 * filter by. Run by {@see UsersRepository::page()}.
 */
final class UsersTable extends DataTable
{
    public function from(): string
    {
        return 'users';
    }

    public function columns(): array
    {
        return [
            Column::int('id')->sortable()->filterable(),
            Column::string('username')->sortable()->searchable()->filterable(),
            Column::string('display_name')->sortable()->searchable(),
            Column::string('email')->sortable()->searchable()->filterable(),
            Column::dateTime('created_at')->sortable()->filterable(),
        ];
    }

    public function defaultSort(): string
    {
        return 'username';
    }
}
