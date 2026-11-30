<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Pricing\QuotePriceRequest;
use App\Http\Resources\Pricing\PricingQuote;
use App\Http\Resources\Pricing\PricingQuoteWithCredit;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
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
 * A seat at an event, and its materials, are priced as registering charges them, for whom each is: the
 * caller signed in, or a child the caller may register named by `personId`, at the member's price for a
 * person in good standing or in grace and at the nonmember's otherwise ({@see RegistrationChecks::seatCharge()});
 * a caller signed in as nobody is quoted the member's price.
 * A signed-in caller is also told what of their credit would come off the total and what their saved method
 * would be charged (PAY-32), the amount a page that registers them shows and sends back; a caller signed in
 * as nobody has none.
 *
 * A wrong discount code is a guess at a secret. A code that is unknown, used up, ended, not yet begun,
 * not for this caller or for nothing asked is one answer, `codeRefused`, in the same words, and each is
 * counted once, as a failure of its class by the rate limit step. A guess, a code that is unknown or that
 * this caller may not use today, is also written as a refused credential against the caller's address
 * ({@see DiscountRedemptions::isGuess()}); a real code that takes nothing off what was asked is not; an address past the class's failure number is answered `overLimit`, with
 * `Retry-After`, before its code is looked at. It names no target, since it takes no address.
 */
final readonly class QuotePrice
{
    /**
     * @param  PriceQuotes  $quotes  The price quote.
     * @param  QuotableThings  $things  What a type and an id name.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  FailureLimit  $failures  Records each refused guess against the caller's address.
     * @param  DiscountRedemptions  $redemptions  Whether a code is a guess.
     * @param  LedgerReader  $ledger  What of the caller's credit comes off the total.
     * @param  PersonRecords  $people  The caller signed in, whose credit it is, and each person a seat is for.
     * @param  PermissionAnswer  $permissions  Whether the caller may register a person a seat is named for.
     */
    public function __construct(
        private PriceQuotes $quotes,
        private QuotableThings $things,
        private MembershipDays $days,
        private FailureLimit $failures,
        private DiscountRedemptions $redemptions,
        private LedgerReader $ledger,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Price it.
     *
     * @param  QuotePriceRequest  $request  The thing or the items, and the code.
     * @return PricingQuoteWithCredit|Refusal A refusal: `unknownReference` for a thing that is nothing of its
     *                                        type the public can buy by that id or amount; `codeRefused` for a
     *                                        code that cannot be used; `currencyRefused` for an amount in another
     *                                        currency; `unknownReference` naming `personId` for a person the
     *                                        caller is not and may not register; `priceUnavailable` for a price a rule could not work out.
     *
     * @throws \LogicException When the price quote answers no line for what was asked, which it never does.
     */
    public function __invoke(QuotePriceRequest $request): PricingQuoteWithCredit|Refusal
    {
        $code = $request->code();
        $day = $this->days->today();
        $caller = Caller::of($request);
        $personId = $caller->signedInPersonId()?->value;
        $signedIn = $personId === null ? null : $this->people->find($personId);
        $items = [];
        foreach ($request->items() as $position => $asked) {
            $personField = $request->has('items') ? "items.{$position}.personId" : 'personId';
            $for = $asked['personId'] === null ? $signedIn : InputRecords::of($request)->one($personField, Person::class);
            // A person named is the caller or one they may register, as registering asks; anyone else is
            // answered as nobody, so the price tells nothing of another person's standing.
            if ($asked['personId'] !== null && ($for === null || ($for->id !== $signedIn?->id && $this->permissions->forRecord($caller, Permission::EventsEventRegistrationMineCreate, $for) !== true))) {
                return ResolveInputIds::unknown($personField);
            }
            $item = $this->things->find($asked['type'], new QuoteAsk($asked['thingId'], $asked['amount'], $day, $for, $asked['pricingLevelId']));
            if ($item === null) {
                $field = $request->has('items') ? "items.{$position}.thingId" : 'thingId';

                return new Refusal(RefusalCode::UnknownReference, 'There is nothing of that type to price by what was sent.', 'No thing of the type the public can buy is named by thingId or amount.', [$field => 'Nothing to price by this.']);
            }
            for ($each = 0; $each < $asked['quantity']; $each++) {
                $items[] = $item;
            }
        }
        $guess = $code !== null && $this->redemptions->isGuess($code, $this->redemptions->payer($personId), $day);
        $lines = $this->quotes->quote(new PriceRequest($items, $day, $personId, $code));
        if ($lines instanceof Refusal) {
            if ($lines->code === RefusalCode::CodeRefused && $guess) {
                $this->failures->recordRefusedCredential(AddressFacts::of($request)->callerAddress());
            }

            return $lines;
        }
        if ($lines === []) {
            throw new \LogicException('The price quote answered no line for what was asked.');
        }

        $quote = PricingQuote::of($lines);

        return PricingQuoteWithCredit::of($quote, $signedIn === null ? 0 : $this->ledger->creditApplied($signedIn, $quote->total->amount));
    }
}
