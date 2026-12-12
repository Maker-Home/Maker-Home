<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Which permissions a person holds now by their standing alone (docs/design.md DIR-2, PRM-8, PRM-11): the
 * permission function's own answer, so a list of what a person may do carries them beside what roles give,
 * and a screen that decides from that list offers them. And the keys a caller holds apart from any one
 * record, which the read of who is calling answers (R580).
 */
interface StandingPermissions
{
    /**
     * The permissions marked as held in good standing that the person holds now, being in good standing
     * or in grace, in the catalogue's order; none for a person whose standing is not.
     *
     * @param  Person  $person  The person.
     * @return list<Permission>
     */
    public function listGrantedByStatus(Person $person): array;

    /**
     * The permissions the caller holds apart from any one record, in the catalogue's order, each once:
     * what the person's roles give, for every record or within a limit, whether or not the roles' powers
     * are live now, and what they hold by their standing. Nothing a relationship to one record gives,
     * since that is asked of each record. None for a token that carries none of its person's roles, such
     * as a link's, and none for a call with no person's token.
     *
     * @param  Caller  $caller  Who is calling.
     * @return list<Permission>
     */
    public function listGrantedWithoutRecords(Caller $caller): array;
}
