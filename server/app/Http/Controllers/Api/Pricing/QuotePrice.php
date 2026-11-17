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
 * Ask the price of a thing, or of several (docs/design.md PAY-17, PAY-68, PAY-70, INT-10): a type of thing
 * and its id, or the amount the payer chose, or several such things in `items`, each as many times as its
 * quantity, and a discount code, priced for today as they would be invoiced together, with each discount and
 * each tax by name, and the total. Several things are one request to the price quote, as one invoice's lines
 * are, so an amount off is shared across them as the invoice shares it, and the page that registers a member
 * for a seat and its materials shows the price the invoice charges. Prices are before tax, and tax is shown as its own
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
     * @param  QuotableThings  $things  What a type and an id name.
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
     * @param  QuotePriceRequest  $request  The thing or the items, and the code.
     * @return PricingQuote|RefusalResponse|Refusal A refusal: `unknownReference` for a thing that is nothing
     *                                              of its type the public can buy by that id or amount; `codeRefused` for a
     *                                              code that cannot be used; `currencyRefused` for an amount
     *                                              in another currency; `priceUnavailable` for a price a rule
     *                                              could not work out. The answer `overLimit`, with
     *                                              `Retry-After`, for an address past its number of refused
     *                                              codes.
     *
     * @throws \LogicException When the price quote answers no line for what was asked, which it never does.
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
        $items = [];
        foreach ($request->items() as $position => $asked) {
            $item = $this->things->find($asked['type'], new QuoteAsk($asked['thingId'], $asked['amount'], $day));
            if ($item === null) {
                $field = $request->has('items') ? "items.{$position}.thingId" : 'thingId';

                return new Refusal(RefusalCode::UnknownReference, 'There is nothing of that type to price by what was sent.', 'No thing of the type the public can buy is named by thingId or amount.', [$field => 'Nothing to price by this.']);
            }
            for ($each = 0; $each < $asked['quantity']; $each++) {
                $items[] = $item;
            }
        }
        $lines = $this->quotes->quote(new PriceRequest($items, $day, Caller::of($request)->signedInPersonId()?->value, $code));
        if ($lines instanceof Refusal) {
            return $lines->code === RefusalCode::CodeRefused ? ($this->guesses->refusedCredential($address) ?? $lines) : $lines;
        }
        if ($lines === []) {
            throw new \LogicException('The price quote answered no line for what was asked.');
        }

        return PricingQuote::of($lines);
    }
}
