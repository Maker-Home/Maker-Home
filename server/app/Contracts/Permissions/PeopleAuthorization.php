<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Which of many people a caller holds a permission for, as the permission function answers an operation
 * on one person's record that is open to its every-record key and its mine twin (docs/design.md SEC-10,
 * PRM-15, API-5): every one of them where the caller holds the key for every record, and otherwise those the
 * twin's built-in relationships reach, read for them all in a few statements however many there are. It
 * stamps no holding as used. A holding limited to some records gives none here, so it never answers more
 * than the read of one record would.
 */
interface PeopleAuthorization
{
    /**
     * The people the caller holds the permission for.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $every  The every-record key; its mine twin's relationships are asked beside it.
     * @param  list<Person>  $people  The people.
     * @return array<int, true> By the row keys of those held.
     */
    public function listAuthorizedPeopleUnstamped(Caller $caller, Permission $every, array $people): array;
}
