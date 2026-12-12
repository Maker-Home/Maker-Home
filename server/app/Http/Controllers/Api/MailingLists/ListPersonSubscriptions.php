<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Resources\MailingLists\MailingListPersonSubscriptions;
use App\Models\People\Person;
use App\Services\MailingLists\SubscriptionResources;

/**
 * Read what a person is sent of the mailing lists (docs/design.md MSG-5, POR-9): at the email address
 * known to be theirs, whether it left every list, and each list that concerns them, with whether they are
 * sent it now. Only the person reads it, signed in or by their personal token. A person with no address
 * known to be theirs is sent nothing, and is shown no list.
 */
final readonly class ListPersonSubscriptions
{
    /**
     * @param  SubscriptionResources  $resources  The person's lists.
     */
    public function __construct(private SubscriptionResources $resources) {}

    /**
     * Read it.
     *
     * @param  Person  $personId  The person the path names.
     */
    public function __invoke(Person $personId): MailingListPersonSubscriptions
    {
        return $this->resources->forPerson($personId);
    }
}
