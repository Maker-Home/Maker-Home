<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Resources\MailingLists\MailingListAddressSubscriptions;
use App\Services\MailingLists\SubscriptionResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read what an address is sent (docs/design.md MSG-5, SEC-32, R56): what the page a link to manage an
 * address's subscriptions opens shows, with the token that link was exchanged for, which may name no
 * person: the address is the token's subject, and the answer holds no field of any person. Whether it left
 * every list, and each list that concerns it, with whether it is sent it now. Reading it changes nothing.
 */
final readonly class ListAddressSubscriptions
{
    /**
     * @param  SubscriptionResources  $resources  The address and its lists.
     */
    public function __construct(private SubscriptionResources $resources) {}

    /**
     * Read it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @return MailingListAddressSubscriptions|Refusal A refusal with code `notFound` where the token was
     *                                                 issued for no address.
     */
    public function __invoke(Request $request): MailingListAddressSubscriptions|Refusal
    {
        $address = $this->resources->addressOfToken(Caller::of($request));

        return $address === null ? StandardRefusals::notFound() : $this->resources->forAddress($address);
    }
}
