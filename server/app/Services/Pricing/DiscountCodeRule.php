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
 * The price rule of discounts (docs/design.md PAY-17, MEM-23, INT-10): it takes off, before tax (the plan's
 * decision 15), what one discount gives from each line it applies to: the code the request carries, or a
 * discount that applies by itself to people with an affiliation, whichever takes more off across the request,
 * never both, a tie going to the typed code. It is the one place "never both" is decided.
 *
 * The candidates are gathered once for a request: the typed code, if any, and each discount that applies
 * by itself whose days and person allow. A discount applies to a charged line that may be discounted, of
 * its type, or of any type where it names none, and never to a type of {@see self::NEVER_DISCOUNTED}: a
 * donation, or a line that gives money back. A discount limited to an affiliation applies only to
 * a line whose person, the one it is for or else the payer, holds an affiliation of that type on the day
 * ({@see DiscountRedemptions::holding()}). A share comes off each such line, rounded half up. An amount
 * comes off once in all, shared across those lines in proportion to their prices by their positions in the
 * request ({@see Allocation}), the units left over going to the largest line first, and between lines of
 * equal price by each line's type, what it is for and its own class, so neither the order of the lines nor
 * one item standing at two positions changes what comes off, and no line passes below nothing. It never
 * applies to a line a free month covers.
 *
 * A typed code that cannot be used, or that applies to no line of the request, no line's person holding
 * its affiliation among the causes, denies every line with `codeRefused`: the payer is told the code does not
 * work, and never charged without the discount they asked for. Which limit failed is never said. A typed
 * code that takes less off than a discount that applies by itself is no refusal: the better price is
 * charged, and the code is not claimed. A discount that applies by itself and applies to nothing, or whose
 * amount is in another currency, is simply not a candidate. Its adjustments are named `discountCode` for a
 * typed code and `affiliationDiscount` for one that applied by itself, each with the discount's words.
 */
final readonly class DiscountCodeRule implements PriceRule
{
    /** The rule's name, and the name of a typed code's adjustments. */
    public const string NAME = 'discountCode';

    /** The name of the adjustments of a discount that applied by itself. */
    public const string BY_ITSELF = 'affiliationDiscount';

    /**
     * The types of line no code ever applies to: a donation, and a line that gives money back. A code is
     * never made for one of these.
     *
     * @var list<InvoiceLineType>
     */
    public const array NEVER_DISCOUNTED = [InvoiceLineType::Donation, InvoiceLineType::PlanChangeCredit];

    /** What the log and the developer are told of a refused code: the same whatever made it so. */
    private const string REFUSED = 'The code is unknown, outside its days, not for this payer, used up, or for nothing in the request.';

    /** @var \WeakMap<PriceRequest, PriceVerdict|array{rule: string, words: string, offs: array<int, int>}|null> The discount chosen for each request priced, so it is chosen once. */
    private \WeakMap $chosen;

    /**
     * @param  DiscountRedemptions  $redemptions  The judge of a code's limits, and who holds an affiliation.
     */
    public function __construct(private DiscountRedemptions $redemptions)
    {
        $this->chosen = new \WeakMap;
    }

    /**
     * The rule's name.
     */
    #[\Override]
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * What the discount chosen for the request takes off the line at one position.
     *
     * @param  DueItem  $item  The line, at its list price.
     * @param  int  $position  The line's position among the request's items.
     * @param  PriceRequest  $request  The request, with the code, the payer and the order that asks.
     */
    #[\Override]
    public function adjust(DueItem $item, int $position, PriceRequest $request): PriceVerdict
    {
        if (! $this->chosen->offsetExists($request)) {
            $this->chosen[$request] = $this->choose($request);
        }
        $chosen = $this->chosen[$request];
        if ($chosen === null || $chosen instanceof PriceVerdict) {
            return $chosen ?? PriceVerdict::priced();
        }
        $off = $chosen['offs'][$position] ?? 0;

        return PriceVerdict::priced($off === 0 ? [] : [new PriceAdjustment(new Money($off, $item->amount->currency)->negated(), $chosen['words'], $chosen['rule'])]);
    }

    /**
     * Whether an adjustment is one this rule made: a typed code's, or a discount's that applied by itself.
     *
     * @param  PriceAdjustment  $adjustment  The adjustment.
     */
    public static function made(PriceAdjustment $adjustment): bool
    {
        return in_array($adjustment->rule, [self::NAME, self::BY_ITSELF], true);
    }

    /**
     * The discount the request is priced with: the typed code or the discount that applies by itself that
     * takes more off, a tie to the typed code; the denial of a typed code that cannot be used; null for none.
     *
     * @param  PriceRequest  $request  The request.
     * @return PriceVerdict|array{rule: string, words: string, offs: array<int, int>}|null
     */
    private function choose(PriceRequest $request): PriceVerdict|array|null
    {
        $payer = $this->redemptions->payer($request->payerPersonId);
        $holders = $this->redemptions->holderKeys(array_map(static fn (DueItem $item): ?string => $item->personId ?? $request->payerPersonId, $request->items));
        $typed = null;
        if ($request->code !== null) {
            $code = $this->redemptions->findByCode($request->code);
            if ($code === null || ! $this->redemptions->usable($code, $payer, $request->date, $request->order, array_values(array_filter($holders, static fn (?int $key): bool => $key !== null)))) {
                return PriceVerdict::denied(PriceDenialReason::CodeRefused, self::REFUSED);
            }
            $offs = $this->offs($code, $request, $holders);
            if ($offs === []) {
                return PriceVerdict::denied(PriceDenialReason::CodeRefused, self::REFUSED);
            }
            if ($offs === null) {
                return PriceVerdict::denied(PriceDenialReason::CurrencyRefused, 'The code takes off an amount in another currency from the line\'s.');
            }
            $typed = ['rule' => self::NAME, 'words' => $code->words, 'offs' => $offs];
        }
        $best = null;
        foreach ($this->redemptions->applyingByThemselves($request->date) as $discount) {
            if ($discount->for_person_id !== null && $discount->for_person_id !== $payer?->id) {
                continue;
            }
            $offs = $this->offs($discount, $request, $holders);
            if ($offs !== null && $offs !== [] && ($best === null || array_sum($offs) > array_sum($best['offs']))) {
                $best = ['rule' => self::BY_ITSELF, 'words' => $discount->words, 'offs' => $offs];
            }
        }
        if ($typed !== null && ($best === null || array_sum($typed['offs']) >= array_sum($best['offs']))) {
            return $typed;
        }

        return $best;
    }

    /**
     * What a discount takes off each line it applies to, by position, in minor units.
     *
     * @param  DiscountCode  $code  The discount.
     * @param  PriceRequest  $request  The request.
     * @param  array<int, ?int>  $holders  Each line's person's row key, by position.
     * @return ?array<int, int> By position, only the lines it applies to; empty where it applies to none; null
     *                          where its amount is in another currency from a line's.
     */
    private function offs(DiscountCode $code, PriceRequest $request, array $holders): ?array
    {
        $holding = $this->redemptions->holding($code, $holders, $request->date);
        $applies = [];
        foreach ($request->items as $position => $item) {
            if (($holding[$position] ?? false) && self::appliesTo($code, $item)) {
                $applies[$position] = $item;
            }
        }
        $offs = [];
        foreach ($applies as $position => $item) {
            $off = $this->amountOff($code, $item, $position, $applies);
            if ($off === null) {
                return null;
            }
            $offs[$position] = $off;
        }

        return $offs;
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
     * Whether a code applies to a line: a charged line that may be discounted, of a type a code can apply
     * to, of the code's type where it names one, and not one a free month covers, which the free month
     * takes off whole.
     *
     * @param  DiscountCode  $code  The code.
     * @param  DueItem  $item  The line.
     */
    private static function appliesTo(DiscountCode $code, DueItem $item): bool
    {
        return $item->amount->amount > 0
            && $item->discountable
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
        $details = array_map(static fn (DueItem $each): string => $each->type->value."\n".$each->forId."\n".($each->taxClassKey ?? ''), $applies);

        return self::shares($amount, $prices, $details)[$position]->amount;
    }

    /**
     * An amount off divided among the lines it applies to (PAY-17): by their prices, no line given more
     * than its price, and the units left over to the largest line first, then by the line's own facts, then
     * by position. The order is a fact of the lines, so that their order in the request changes nothing.
     *
     * @param  Money  $amount  The amount off.
     * @param  array<int, int>  $prices  Each line's price, in minor units, by position.
     * @param  array<int, string>  $details  Each line's facts by position: its type, what it is for and its tax class.
     * @return array<int, Money> Each line's share, by position.
     */
    public static function shares(Money $amount, array $prices, array $details): array
    {
        $order = array_keys($prices);
        usort($order, static fn (int $one, int $other): int => [$prices[$other], $details[$one], $one] <=> [$prices[$one], $details[$other], $other]);

        return Allocation::of($amount, $prices, $order, $prices);
    }
}
