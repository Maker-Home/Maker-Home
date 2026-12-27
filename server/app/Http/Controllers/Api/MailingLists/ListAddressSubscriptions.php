<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\MailingLists\ListAddressSubscriptionsRequest;
use App\Http\Resources\MailingLists\MailingListAddressOptionList;
use App\Services\MailingLists\SubscriptionResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * List the mailing lists that concern an address (MSG-5, SEC-32), the first made first, each with whether it is
 * sent it now, kept to those it is sent or not where asked, and beside every page the address and whether it
 * left every list. The page a link to manage an address's subscriptions opens calls it. Called with the token
 * that link was exchanged for, which may name no person: the address is the token's subject, and the answer
 * holds no field of any person. Reading it changes nothing.
 */
final readonly class ListAddressSubscriptions
{
    /**
     * @param  SubscriptionResources  $resources  The address and its lists.
     */
    public function __construct(private SubscriptionResources $resources) {}

    /**
     * One page of the lists.
     *
     * @param  ListAddressSubscriptionsRequest  $request  The filter and the page.
     * @return MailingListAddressOptionList|Refusal A refusal with code `notFound` where the token was issued for
     *                                              no address, or `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListAddressSubscriptionsRequest $request): MailingListAddressOptionList|Refusal
    {
        $address = $this->resources->addressOfToken(Caller::of($request));

        return $address === null ? StandardRefusals::notFound() : $this->resources->pageForAddress($address, $request->page(), $request->subscribed());
    }
}
