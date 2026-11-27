<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\PriceDenialReason;
use App\Models\Pricing\DiscountCode;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Memberships\Money;
use App\Support\Money\Allocation;
use App\Support\Pricing\Millionths;

/**
 * The price rule of a discount code (docs/design.md PAY-17, INT-10): where the request carries a code, it
 * takes off what the code gives from each line the code applies to, before tax (the plan's decision 15).
 *
 * A code applies to a charged line of its type, or of any type where it names none, and never to a type
 * of {@see self::NEVER_DISCOUNTED}: a donation, or a line that gives money back. A share comes off each
 * such line, rounded half up. An amount comes off once in all, shared across those lines in proportion to
 * their prices by their positions in the request ({@see Allocation}), the units left over going to the
 * largest line first, and between lines of equal price by each line's type, what it is for and its own
 * class, so neither the order of the lines nor one item standing at two positions changes what comes off,
 * and no line passes below nothing. It
 * never applies to a line a free month covers. A code that cannot be used, or that applies to no line of
 * the request, denies every line with
 * `codeRefused`: the payer is told the code does not work, and never charged without the discount they
 * asked for. Which limit failed is never said.
 */
final readonly class DiscountCodeRule implements PriceRule
{
    /** The rule's name. */
    public const string NAME = 'discountCode';

    /**
     * The types of line no code ever applies to: a donation, and a line that gives money back. A code is
     * never made for one of these.
     *
     * @var list<InvoiceLineType>
     */
    public const array NEVER_DISCOUNTED = [InvoiceLineType::Donation, InvoiceLineType::PlanChangeCredit];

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
     * What the request's code takes off the line at one position.
     *
     * @param  DueItem  $item  The line, at its list price.
     * @param  int  $position  The line's position among the request's items.
     * @param  PriceRequest  $request  The request, with the code, the payer and the order that asks.
     */
    #[\Override]
    public function adjust(DueItem $item, int $position, PriceRequest $request): PriceVerdict
    {
        if ($request->code === null) {
            return PriceVerdict::priced();
        }
        $code = $this->redemptions->findByCode($request->code);
        if (! $this->redemptions->usable($code, $this->redemptions->payer($request->payerPersonId), $request->onDay, $request->order) || $code === null) {
            return PriceVerdict::denied(PriceDenialReason::CodeRefused, self::REFUSED);
        }
        $applies = array_filter($request->items, static fn (DueItem $each): bool => self::appliesTo($code, $each));
        if ($applies === []) {
            return PriceVerdict::denied(PriceDenialReason::CodeRefused, self::REFUSED);
        }
        if (! isset($applies[$position])) {
            return PriceVerdict::priced();
        }
        $off = $this->amountOff($code, $item, $position, $applies);
        if ($off === null) {
            return PriceVerdict::denied(PriceDenialReason::CurrencyRefused, 'The code takes off an amount in another currency from the line\'s.');
        }

        return PriceVerdict::priced($off === 0 ? [] : [new PriceAdjustment(new Money($off, $item->amount->currency)->negated(), $code->words, self::NAME)]);
    }

    /**
     * Whether a code can apply to a type of line at all: any type but those never discounted.
     *
     * @param  InvoiceLineType  $type  The type.
     */
    public static function canApplyTo(InvoiceLineType $type): bool
    {
        return ! in_array($type, self::NEVER_DISCOUNTED, true);
    }

    /**
     * Whether a code applies to a line: a charged line of a type a code can apply to, of the code's type
     * where it names one, and not one a free month covers, which the free month takes off whole.
     *
     * @param  DiscountCode  $code  The code.
     * @param  DueItem  $item  The line.
     */
    private static function appliesTo(DiscountCode $code, DueItem $item): bool
    {
        return $item->amount->amount > 0
            && $item->freeMonthReason === null
            && self::canApplyTo($item->type)
            && ($code->line_type === null || $code->line_type === $item->type);
    }

    /**
     * What a code takes off the line at one position, in minor units, never more than the line's price.
     *
     * @param  DiscountCode  $code  The code.
     * @param  DueItem  $item  The line.
     * @param  int  $position  The line's position.
     * @param  array<int, DueItem>  $applies  Every line of the request the code applies to, by position, the
     *                                        line among them.
     * @return ?int Null where the code's amount is in another currency from the line's.
     */
    private function amountOff(DiscountCode $code, DueItem $item, int $position, array $applies): ?int
    {
        $amount = $code->amountOff();
        if ($amount === null) {
            return min($item->amount->amount, Millionths::shareOf($item->amount, (int) $code->share_off_millionths)->amount);
        }
        if ($amount->currency !== $item->amount->currency) {
            return null;
        }
        $prices = array_map(static fn (DueItem $each): int => $each->amount->amount, $applies);
        $facts = array_map(static fn (DueItem $each): string => $each->type->value."\n".$each->forId."\n".($each->taxClassKey ?? ''), $applies);

        return self::shares($amount, $prices, $facts)[$position]->amount;
    }

    /**
     * An amount off divided among the lines it applies to (PAY-17): by their prices, no line given more
     * than its price, and the units left over to the largest line first, then by the line's own facts, then
     * by position. The order is a fact of the lines, so that their order in the request changes nothing.
     *
     * @param  Money  $amount  The amount off.
     * @param  array<int, int>  $prices  Each line's price, in minor units, by position.
     * @param  array<int, string>  $facts  Each line's facts by position: its type, what it is for and its tax class.
     * @return array<int, Money> Each line's share, by position.
     */
    public static function shares(Money $amount, array $prices, array $facts): array
    {
        $order = array_keys($prices);
        usort($order, static fn (int $one, int $other): int => [$prices[$other], $facts[$one], $one] <=> [$prices[$one], $facts[$other], $other]);

        return Allocation::of($amount, $prices, $order, $prices);
    }
}
