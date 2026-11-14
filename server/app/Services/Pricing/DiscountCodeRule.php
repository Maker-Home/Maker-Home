<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Pricing\PriceDenialReason;
use App\Models\Pricing\DiscountCode;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Memberships\Money;
use App\Support\Pricing\Millionths;

/**
 * The price rule of a discount code (docs/design.md PAY-17, INT-10): where the request carries a code, it
 * takes off what the code gives from each line the code applies to, before tax (the plan's decision 15).
 *
 * A code applies to a charged line of its kind, or of any kind where it names none, and never to a
 * donation or to a line that gives money back. A share comes off each such line, rounded half up. An
 * amount comes off once in all, from the lines in the request's order, each line giving up to its own
 * price, so no line passes below nothing. A code that cannot be used, or that applies to no line of the
 * request, denies every line with `codeRefused`: the payer is told the code does not work, and never
 * charged without the discount they asked for. Which limit failed is never said.
 */
final readonly class DiscountCodeRule implements PriceRule
{
    /** The rule's name. */
    public const string NAME = 'discountCode';

    /** What the log and the developer are told of a refused code: the same whatever made it so. */
    private const string REFUSED = 'The code is unknown, outside its days, not for this payer, used up, or for nothing in the request.';

    /**
     * @param  DiscountRedemptions  $redemptions  The judge of a code's limits.
     */
    public function __construct(private DiscountRedemptions $redemptions) {}

    /**
     * The rule's name.
     */
    #[\Override]
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * What the request's code takes off one line.
     *
     * @param  DueItem  $item  The line, at its list price.
     * @param  PriceRequest  $request  The request, with the code and the payer.
     */
    #[\Override]
    public function adjust(DueItem $item, PriceRequest $request): PriceVerdict
    {
        if ($request->code === null) {
            return PriceVerdict::priced();
        }
        $code = $this->redemptions->findByCode($request->code);
        if (! $this->redemptions->usable($code, $this->redemptions->payer($request->payerPersonId), $request->onDay) || $code === null) {
            return PriceVerdict::denied(PriceDenialReason::CodeRefused, self::REFUSED);
        }
        $applies = array_values(array_filter($request->items, static fn (DueItem $each): bool => self::appliesTo($code, $each)));
        if ($applies === []) {
            return PriceVerdict::denied(PriceDenialReason::CodeRefused, self::REFUSED);
        }
        if (! self::appliesTo($code, $item)) {
            return PriceVerdict::priced();
        }
        $off = $this->amountOff($code, $item, $applies);
        if ($off === null) {
            return PriceVerdict::denied(PriceDenialReason::CurrencyRefused, 'The code takes off an amount in another currency from the line\'s.');
        }

        return PriceVerdict::priced($off === 0 ? [] : [new PriceAdjustment(new Money(-$off, $item->amount->currency), $code->words, self::NAME)]);
    }

    /**
     * Whether a code applies to a line: a charged line, not a donation, of the code's kind where it names
     * one.
     *
     * @param  DiscountCode  $code  The code.
     * @param  DueItem  $item  The line.
     */
    private static function appliesTo(DiscountCode $code, DueItem $item): bool
    {
        return $item->amount->amount > 0
            && $item->kind !== InvoiceLineKind::Donation
            && ($code->line_kind === null || $code->line_kind === $item->kind);
    }

    /**
     * What a code takes off one line it applies to, in minor units, never more than the line's price.
     *
     * @param  DiscountCode  $code  The code.
     * @param  DueItem  $item  The line.
     * @param  list<DueItem>  $applies  Every line of the request the code applies to, in order, the line among them.
     * @return ?int Null where the code's amount is in another currency from the line's.
     */
    private function amountOff(DiscountCode $code, DueItem $item, array $applies): ?int
    {
        $amount = $code->amountOff();
        if ($amount === null) {
            return min($item->amount->amount, Millionths::shareOf($item->amount->amount, (int) $code->share_off_millionths));
        }
        if ($amount->currency !== $item->amount->currency) {
            return null;
        }
        $left = $amount->amount;
        foreach ($applies as $each) {
            $taken = min($each->amount->amount, $left);
            if ($each === $item) {
                return $taken;
            }
            $left -= $taken;
        }

        return 0;
    }
}
