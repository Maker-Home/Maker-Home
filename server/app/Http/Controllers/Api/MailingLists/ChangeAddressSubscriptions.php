<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\MailingLists\ListSubscriptionWay;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Http\Requests\MailingLists\ChangeAddressSubscriptionsRequest;
use App\Http\Resources\MailingLists\MailingListAddressSubscriptions;
use App\Services\Broadcasts\BroadcastRecipients;
use App\Services\MailingLists\SubscriptionChoices;
use App\Services\MailingLists\SubscriptionResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Choose what an address is sent (docs/design.md MSG-5, SEC-32, R56): the press on the page a link to
 * manage an address's subscriptions opens, with the token that link was exchanged for, which may name no
 * person. The lists named are chosen and every other list shown is left, or the address leaves every list,
 * a computed list's included. Each choice is the address's owner's own act, kept for ever; one that would
 * change nothing writes nothing. A list the import source is in charge of is not changed here. Where the
 * link came in a broadcast's email, each list it leaves names that broadcast, so the broadcast's results count it.
 */
final readonly class ChangeAddressSubscriptions
{
    /**
     * @param  SubscriptionResources  $resources  The address and its lists.
     * @param  SubscriptionChoices  $choices  Makes the choices.
     * @param  SinglePurposeLinkRepository  $links  The link the token was exchanged from.
     * @param  BroadcastRecipients  $recipients  The broadcast whose email carried that link, which each list left names (MSG-4).
     */
    public function __construct(
        private SubscriptionResources $resources,
        private SubscriptionChoices $choices,
        private SinglePurposeLinkRepository $links,
        private BroadcastRecipients $recipients,
    ) {}

    /**
     * Choose.
     *
     * @param  ChangeAddressSubscriptionsRequest  $request  The choices.
     * @return MailingListAddressSubscriptions|Refusal What the address is sent after; a refusal with code
     *                                                 `notFound` where the token was issued for no
     *                                                 address, `unknownReference` naming `subscribed` for
     *                                                 a list not shown to it, and `inChargeElsewhere` for
     *                                                 a change of a list the import source is in charge of.
     */
    public function __invoke(ChangeAddressSubscriptionsRequest $request): MailingListAddressSubscriptions|Refusal
    {
        $address = $this->resources->addressOfToken(Caller::of($request));
        if ($address === null) {
            return StandardRefusals::notFound();
        }
        $caller = Caller::of($request);
        $linkId = $caller->signInSessionId === null ? null : $this->links->findLinkId($caller->signInSessionId);
        $broadcastId = $linkId === null ? null : $this->recipients->broadcastOfLink($linkId->value);
        $choices = $this->choices->choose($address, $request->subscribed(), $request->everyListLeft(), ListSubscriptionWay::Link, ListUnsubscribeWay::Link, null, $broadcastId);

        return $choices instanceof Refusal ? $choices : $this->resources->forAddress($address, $choices);
    }
}
