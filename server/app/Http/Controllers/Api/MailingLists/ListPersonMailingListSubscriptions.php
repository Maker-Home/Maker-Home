<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\MailingLists\ListPersonMailingListSubscriptionsRequest;
use App\Http\Resources\MailingLists\MailingListOptionList;
use App\Models\People\Person;
use App\Services\MailingLists\SubscriptionResources;
use App\Support\Refusal;

/**
 * List the mailing lists that concern a person (MSG-5, POR-9), the first made first: at the email address
 * known to be theirs, each with whether they are sent it now, kept to those they are sent or not where asked,
 * and beside every page whether they have such an address and whether it left every list. The portal's page
 * of the person's lists calls it when it opens. Only the person reads it, signed in or by their personal
 * token. A person with no address known to be theirs is sent nothing, and is given no list.
 */
final readonly class ListPersonMailingListSubscriptions
{
    /**
     * @param  SubscriptionResources  $resources  The person's lists.
     */
    public function __construct(private SubscriptionResources $resources) {}

    /**
     * One page of the lists.
     *
     * @param  ListPersonMailingListSubscriptionsRequest  $request  The filter and the page.
     * @param  Person  $personId  The person the path names.
     * @return MailingListOptionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPersonMailingListSubscriptionsRequest $request, Person $personId): MailingListOptionList|Refusal
    {
        return $this->resources->pageForPerson($personId, $request->page(), $request->subscribed());
    }
}
