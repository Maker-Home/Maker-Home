<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Links;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Http\Requests\Links\ExchangeSinglePurposeLinkRequest;
use App\Http\Resources\Links\ExchangedLinkToken;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Api\AddressFacts;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * Exchange a single-purpose link's secret for a token of its kind's scope (docs/design.md API-19, SEC-32,
 * R56): the token, when it ends, what the link does and the record it is for. The page a link opens calls
 * it at once and takes the secret out of its address; the token then does that one thing, for that one
 * record and what is under it, and nothing else of anyone's, until the record stops standing. Exchanging
 * acts on nothing and uses nothing up, so a link may be opened any number of times: what the link does is
 * a press on that page, and a link that works once stops when that act is done.
 *
 * It is public. Any secret that does not work is one answer, `linkRefused`, in the same words, whether it
 * names no link, or one that ran out, whose act is done, whose record no longer stands or no longer goes
 * to whom the link was sent. Each is counted against the caller's address as a wrong guess at a credential is, and an
 * address past its number of those a minute is answered `overLimit`, with `Retry-After`, before its
 * secret is looked at. It names no target, since it takes no address. Its answer holds the token, so no
 * repeat of it is kept and it carries no idempotency key.
 */
final readonly class ExchangeSinglePurposeLink
{
    /**
     * @param  SinglePurposeLinkService  $links  The links.
     * @param  RefusedCredentialLimit  $guesses  Counts a secret that does not work.
     */
    public function __construct(
        private SinglePurposeLinkService $links,
        private RefusedCredentialLimit $guesses,
    ) {}

    /**
     * Exchange it.
     *
     * @param  ExchangeSinglePurposeLinkRequest  $request  The secret.
     * @return ExchangedLinkToken|RefusalResponse|Refusal A refusal with code `linkRefused` for a secret that
     *                                                    does not work; the answer `overLimit`, with
     *                                                    `Retry-After`, for an address past its number of
     *                                                    secrets that did not.
     */
    public function __invoke(ExchangeSinglePurposeLinkRequest $request): ExchangedLinkToken|RefusalResponse|Refusal
    {
        $address = AddressFacts::of($request)->callerAddress();
        $overLimit = $this->guesses->overLimit($address);
        if ($overLimit !== null) {
            return $overLimit;
        }
        $exchanged = $this->links->exchange($request->secret(), $address);
        if ($exchanged instanceof Refusal) {
            return $this->guesses->refusedCredential($address) ?? $exchanged;
        }

        return ExchangedLinkToken::of($exchanged);
    }
}
