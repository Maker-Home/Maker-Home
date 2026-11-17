<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Requests\MailingLists\UnsubscribeOneClickRequest;
use App\Http\Resources\MailingLists\MailingListOneClickUnsubscribed;
use App\Services\Blasts\BlastRecipients;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Api\AddressFacts;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * A mail application's one-click unsubscribe (docs/design.md MSG-5, SEC-32; decision 47 of the plan): the
 * address the message went to leaves every list at once, with no page and no press, since that is what
 * the request means, kept by the address for ever. It is the one request that acts on a link's secret
 * without a press.
 *
 * It is public, and takes the form the standard for one-click unsubscribes sends. The secret is that of
 * the link to manage the address's subscriptions the message carried, in the query of the address it
 * named, which the web server's log never writes. It is proven by the links part without an exchange: a
 * link of that type whose secret it is, and that works now, names the address, and nothing is made but
 * the unsubscribe, which names the blast whose email carried the link, where one did. The secret is in
 * no log, no audit entry and no kept answer: no idempotency key is taken, since a mail application sends
 * none, and a second request changes nothing. Any secret that does
 * not work is one answer, `linkRefused`, counted against the caller's address as a wrong guess at a
 * credential is; an address past its number of those a minute is answered `overLimit`, with
 * `Retry-After`, before its secret is looked at.
 */
final readonly class UnsubscribeOneClick
{
    /**
     * @param  SinglePurposeLinkService  $links  Proves the secret.
     * @param  ListSubscriptions  $subscriptions  The address and its unsubscribe.
     * @param  RefusedCredentialLimit  $guesses  Counts a secret that does not work.
     * @param  BlastRecipients  $recipients  The blast whose email carried the link, which the unsubscribe names (MSG-4).
     */
    public function __construct(
        private SinglePurposeLinkService $links,
        private ListSubscriptions $subscriptions,
        private RefusedCredentialLimit $guesses,
        private BlastRecipients $recipients,
    ) {}

    /**
     * Unsubscribe.
     *
     * @param  UnsubscribeOneClickRequest  $request  The form and the secret.
     * @return MailingListOneClickUnsubscribed|RefusalResponse|Refusal A refusal with code `linkRefused` for a
     *                                                                 secret that does not work; the answer
     *                                                                 `overLimit`, with `Retry-After`, for
     *                                                                 an address past its number of those.
     */
    public function __invoke(UnsubscribeOneClickRequest $request): MailingListOneClickUnsubscribed|RefusalResponse|Refusal
    {
        $callerAddress = AddressFacts::of($request)->callerAddress();
        $overLimit = $this->guesses->overLimit($callerAddress);
        if ($overLimit !== null) {
            return $overLimit;
        }
        $addressId = $this->links->recordOfSecret(SinglePurposeLinkType::ManageSubscriptions, $request->secret());
        $address = $addressId === null ? null : $this->subscriptions->findAddressById($addressId);
        if ($address === null) {
            return $this->guesses->refusedCredential($callerAddress) ?? new Refusal(RefusalCode::LinkRefused, 'This link does not work. It may have expired.', 'The secret names no link that works now.');
        }
        $linkId = $this->links->linkIdOfSecret(SinglePurposeLinkType::ManageSubscriptions, $request->secret());
        $blastId = $linkId === null ? null : $this->recipients->blastOfLink($linkId->value);
        $this->subscriptions->unsubscribe($address, null, ListUnsubscribeWay::OneClick, false, $blastId);

        return new MailingListOneClickUnsubscribed(true);
    }
}
