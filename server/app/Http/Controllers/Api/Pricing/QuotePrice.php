<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Pricing\QuotePriceRequest;
use App\Http\Resources\Pricing\PricingQuote;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Refusal;

/**
 * Ask the price of a thing (docs/design.md PAY-17, PAY-68, PAY-70, INT-10): a kind of thing and its id, or
 * the amount the payer chose, and a discount code, priced for today as it would be invoiced, with each
 * discount and each tax by name, and the total. Prices are before tax, and tax is shown as its own
 * amount. It is public, writes nothing and claims no use of the code: the use is claimed when a charge is
 * ordered. A signed-in caller is priced as the payer, so a code for one person works for that person; a
 * token issued for one record, such as a single-purpose link's, signs nobody in, and is priced as no caller.
 *
 * A wrong discount code is a guess at a secret. A code that is unknown, used up, ended, not yet begun,
 * not for this caller or for nothing asked is one answer, `codeRefused`, in the same words, and each is
 * counted against the caller's address as a refused credential is; an address past its number of those
 * a minute is answered `overLimit`, with `Retry-After`, before its code is looked at. It names no target,
 * since it takes no address.
 */
final readonly class QuotePrice
{
    /**
     * @param  PriceQuotes  $quotes  The price quote.
     * @param  QuotableThings  $things  What a kind and an id name.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  RefusedCredentialLimit  $guesses  Counts each refused code against the caller's address.
     */
    public function __construct(
        private PriceQuotes $quotes,
        private QuotableThings $things,
        private MembershipDays $days,
        private RefusedCredentialLimit $guesses,
    ) {}

    /**
     * Price it.
     *
     * @param  QuotePriceRequest  $request  The kind, the id or the amount, and the code.
     * @return PricingQuote|RefusalResponse|Refusal A refusal: `unknownReference` for nothing of the kind the
     *                                              public can buy by that id or amount; `codeRefused` for a
     *                                              code that cannot be used; `currencyRefused` for an amount
     *                                              in another currency; `priceUnavailable` for a price a rule
     *                                              could not work out. The answer `overLimit`, with
     *                                              `Retry-After`, for an address past its number of refused
     *                                              codes.
     *
     * @throws \LogicException When the price quote answers no line for the one thing asked, which it never does.
     */
    public function __invoke(QuotePriceRequest $request): PricingQuote|RefusalResponse|Refusal
    {
        $address = AddressFacts::of($request)->callerAddress();
        $code = $request->code();
        if ($code !== null) {
            $overLimit = $this->guesses->overLimit($address);
            if ($overLimit !== null) {
                return $overLimit;
            }
        }
        $day = $this->days->today();
        $item = $this->things->find($request->kind(), new QuoteAsk($request->thingId(), $request->amount(), $day));
        if ($item === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is nothing of that kind to price by what was sent.', 'No thing of the kind the public can buy is named by thingId or amount.', ['thingId' => 'Nothing to price by this.']);
        }
        $lines = $this->quotes->quote(new PriceRequest([$item], $day, Caller::of($request)->signedInPersonId()?->value, $code));
        if ($lines instanceof Refusal) {
            return $lines->code === RefusalCode::CodeRefused ? ($this->guesses->refusedCredential($address) ?? $lines) : $lines;
        }
        if ($lines === []) {
            throw new \LogicException('The price quote answered no line for the one thing asked.');
        }

        return PricingQuote::of($lines);
    }
}
