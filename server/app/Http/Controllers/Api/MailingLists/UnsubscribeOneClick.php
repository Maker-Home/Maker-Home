<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Requests\MailingLists\UnsubscribeOneClickRequest;
use App\Http\Resources\MailingLists\MailingListOneClickUnsubscribed;
use App\Services\Broadcasts\BroadcastRecipients;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Api\AddressDetails;
use App\Support\Refusal;

/**
 * A mail application's one-click unsubscribe (MSG-5, SEC-32): the address the message went to leaves
 * every list at once, with no page and no press, since that is what the request means, kept by the
 * address for ever. It is the one request that acts on a link's secret without a press.
 *
 * It is public, and takes the form the standard for one-click unsubscribes sends. The secret is that of
 * the link to manage the address's subscriptions the message carried, in the query of the address it
 * named, which the web server's log never writes. It is proven by the links part without an exchange: a
 * link of that type whose secret it is, and that works now, names the address, and nothing is made but
 * the unsubscribe, which names the broadcast whose email carried the link, where one did. The secret is in
 * no log, no audit entry and no kept answer: no idempotency key is taken, since a mail application sends
 * none, and a second request changes nothing. Any secret that does
 * not work is one answer, `linkRefused`, written as a refused credential against the caller's address and
 * counted once, as a failure of its class by the rate limit step; an address past the class's failure
 * number is answered `overLimit`, with `Retry-After`, before its secret is looked at.
 */
final readonly class UnsubscribeOneClick
{
    /**
     * @param  SinglePurposeLinkService  $links  Proves the secret.
     * @param  ListSubscriptions  $subscriptions  The address and its unsubscribe.
     * @param  FailureLimit  $failures  Records a secret that does not work.
     * @param  BroadcastRecipients  $recipients  The broadcast whose email carried the link, which the unsubscribe
     *                                           names (MSG-4).
     */
    public function __construct(
        private SinglePurposeLinkService $links,
        private ListSubscriptions $subscriptions,
        private FailureLimit $failures,
        private BroadcastRecipients $recipients,
    ) {}

    /**
     * Unsubscribe.
     *
     * @param  UnsubscribeOneClickRequest  $request  The form and the secret.
     * @return MailingListOneClickUnsubscribed|Refusal A refusal with code `linkRefused` for a secret that does
     *                                                 not work.
     */
    public function __invoke(UnsubscribeOneClickRequest $request): MailingListOneClickUnsubscribed|Refusal
    {
        $addressId = $this->links->recordOfSecret(SinglePurposeLinkType::ManageSubscriptions, $request->secret());
        $address = $addressId === null ? null : $this->subscriptions->findAddressById($addressId);
        if ($address === null) {
            $this->failures->recordRefusedCredential(AddressDetails::of($request)->callerAddress());

            return new Refusal(RefusalCode::LinkRefused, 'This link does not work. It may have expired.', 'The secret names no link that works now.');
        }
        $linkId = $this->links->linkIdOfSecret(SinglePurposeLinkType::ManageSubscriptions, $request->secret());
        $broadcastId = $linkId === null ? null : $this->recipients->broadcastOfLink($linkId->value);
        $this->subscriptions->unsubscribe($address, null, ListUnsubscribeWay::OneClick, false, $broadcastId);

        return new MailingListOneClickUnsubscribed(true);
    }
}
