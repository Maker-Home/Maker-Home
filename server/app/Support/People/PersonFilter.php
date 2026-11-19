<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\Memberships\Standing;
use App\Enums\People\PersonSort;
use App\Enums\People\SavedMethodFilter;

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
     * @param  ?Standing  $standing  Only people who stand so now.
     * @param  ?string  $planId  Only people who hold a membership on this plan, by its public id.
     * @param  ?bool  $suspended  Only people who are, or are not, suspended now.
     * @param  ?bool  $hasSignIn  Only people who have, or have not, a sign-in address.
     * @param  ?bool  $hasChatAccount  Only people who have, or have not, an account tied at a chat transport.
     * @param  PersonSort  $sort  The order.
     * @param  ?SavedMethodFilter  $savedMethod  Only people whose saved payment method is so now.
     * @param  ?bool  $holdsCertificationsToEnter  Only people who do, or do not, hold every certification required to enter, each counting now.
     */
    public function __construct(
        public array $words = [],
        public bool $searchesProfile = false,
        public ?Standing $standing = null,
        public ?string $planId = null,
        public ?bool $suspended = null,
        public ?bool $hasSignIn = null,
        public ?bool $hasChatAccount = null,
        public PersonSort $sort = PersonSort::DisplayName,
        public ?SavedMethodFilter $savedMethod = null,
        public ?bool $holdsCertificationsToEnter = null,
    ) {}
}
