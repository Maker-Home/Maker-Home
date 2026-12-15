<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Services\Permissions\RowsAuthorization;
use App\Support\Api\Caller;

/**
 * The rows of a list a caller reaches, the list form of a record type's read rule (docs/design.md PRM-5,
 * PRM-15): the permission function's own answer, which a list puts into its query, so its rows are cut in
 * SQL by the caller's limits and a program limit's students, never dropped one by one after they are read.
 */
interface ListAuthorization
{
    /**
     * Every row where the caller holds the permission for every record; otherwise what their limited
     * holdings of it reach, with the roles' powers live, and their own rows where the mine twin is built
     * in for its holder. Nothing where none of these holds.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $every  The list's permission for every record.
     * @param  ?Permission  $mine  The list's mine twin, where its rows of the caller's own are given by it; null for none.
     */
    public function getRowsAuthorization(Caller $caller, Permission $every, ?Permission $mine = null): RowsAuthorization;
}
