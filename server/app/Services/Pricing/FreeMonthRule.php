<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Services\Memberships\FreeMonthService;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Memberships\Money;

/**
 * The price rule of a free month (docs/design.md PAY-73): a membership's term that a free month covers, as
 * the billing schedule marks it, is taken off whole, so the line stands at nothing, its tax is nothing and
 * nothing is owed. The change says "Free month: " and the reason the month was given, for the payer. It is
 * first among the price rules, and no other rule takes anything off a line it covers. A free month is not
 * money: the line it leaves at nothing gives nothing back and makes no credit. Each such line uses one month,
 * counted from the lines that carry this rule's change ({@see FreeMonthService}).
 */
final readonly class FreeMonthRule implements PriceRule
{
    /** The rule's name, which the months used are counted by. */
    public const string NAME = FreeMonthService::RULE;

    /**
     * The rule's name.
     */
    #[\Override]
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * The whole of a marked line taken off; nothing of any other.
     *
     * @param  DueItem  $item  The line, at its list price.
     * @param  int  $position  The line's position among the request's items.
     * @param  PriceRequest  $request  The request.
     */
    #[\Override]
    public function adjust(DueItem $item, int $position, PriceRequest $request): PriceVerdict
    {
        if ($item->freeMonthReason === null || $item->amount->amount <= 0) {
            return PriceVerdict::priced();
        }

        return PriceVerdict::priced([new PriceAdjustment(new Money(-$item->amount->amount, $item->amount->currency), self::wordsOf($item->freeMonthReason), self::NAME)]);
    }

    /**
     * What the change says, for the payer.
     *
     * @param  string  $reason  Why the month was given.
     */
    public static function wordsOf(string $reason): string
    {
        return 'Free month: '.$reason;
    }
}
