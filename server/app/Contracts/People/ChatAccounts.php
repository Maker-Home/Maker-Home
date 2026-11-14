<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UntiedChatAccountView;
use Illuminate\Database\Query\Builder;

/**
 * The accounts people have tied at a chat transport (docs/design.md SLK-2, MSG-6), as the people part
 * reads them for a person's record and for the list of people. The messages part keeps them and binds
 * this; until it does, nobody has one.
 */
interface ChatAccounts
{
    /**
     * A person's chat accounts, each as a way to reach them.
     *
     * @param  Person  $person  The person.
     * @return list<ReachablePoint>
     */
    public function of(Person $person): array;

    /**
     * The accounts an admin untied from the person by hand, oldest first, which the match by email never
     * ties to them again.
     *
     * @param  Person  $person  The person.
     * @return list<UntiedChatAccountView>
     */
    public function untiedOf(Person $person): array;

    /**
     * A query of the row keys of the people who have a chat account, for a list to keep to them or leave
     * them out: one column, `person_id`.
     */
    public function holders(): Builder;
}
