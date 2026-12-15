<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\PersonSort;
use App\Enums\People\SavedMethodFilter;
use App\Support\Programs\StudentSet;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which people a list keeps, and in what order (docs/design.md ADM-1, API-5): each filter optional,
 * every one given kept to together. Whether the caller may filter on each is the operation's to check
 * before one is made.
 */
final readonly class PersonFilter
{
    /**
     * @param  list<string>  $words  Words each found in the display name, or in the legal name or the email address where they may be searched.
     * @param  bool  $searchesProfile  Whether a word may be found in the legal name and the address messages go to.
     * @param  ?MembershipStatus  $status  Only people who stand so now.
     * @param  ?string  $planId  Only people who hold a membership on this plan, by its public id.
     * @param  ?bool  $suspended  Only people who are, or are not, suspended now.
     * @param  ?bool  $hasSignIn  Only people who have, or have not, a sign-in address.
     * @param  PersonSort  $sort  The order.
     * @param  ?SavedMethodFilter  $savedMethod  Only people whose saved payment method is so now.
     * @param  ?bool  $holdsCertificationsToEnter  Only people who do, or do not, hold every certification required to enter, each counting now.
     * @param  ?bool  $hasComingRegistration  Only people who have, or have not, a coming registration now.
     * @param  ?bool  $firstTermWaits  Only people who do, or do not, stand pending now only because a paid first term waits for a program (MEM-24).
     * @param  ?StudentSet  $among  Only the people of this set, as the programs part answers it: an instructor's students.
     * @param  ?QueryBuilder  $registered  Only the people of this query (`registrations.person_id`): those registered for a session of the program asked about.
     * @param  ?QueryBuilder  $completed  Only the people of this query (`people.id`): those who completed the program asked about.
     * @param  ?QueryBuilder  $notCompleted  Only the people not of this query (`people.id`): those who completed the program asked to be not completed.
     */
    public function __construct(
        public array $words = [],
        public bool $searchesProfile = false,
        public ?MembershipStatus $status = null,
        public ?string $planId = null,
        public ?bool $suspended = null,
        public ?bool $hasSignIn = null,
        public PersonSort $sort = PersonSort::DisplayName,
        public ?SavedMethodFilter $savedMethod = null,
        public ?bool $holdsCertificationsToEnter = null,
        public ?bool $hasComingRegistration = null,
        public ?StudentSet $among = null,
        public ?bool $firstTermWaits = null,
        public ?QueryBuilder $registered = null,
        public ?QueryBuilder $completed = null,
        public ?QueryBuilder $notCompleted = null,
    ) {}
}
