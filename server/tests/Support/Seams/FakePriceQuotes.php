<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Services\Pricing\FreeMonthRule;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Refusal;

/**
 * A price quote for a test: every thing to bill at its list price with no adjustment and no tax, unless
 * the test gives a thing adjustments or taxes, or has every quote refused with a code its contract
 * names. A thing a free month covers is taken off whole and taxed nothing, as the price rule of free
 * months takes it off. Each request it was asked is kept.
 */
final class FakePriceQuotes implements PriceQuotes
{
    /** @var list<PriceRequest> Each request, in order. */
    public array $requests = [];

    /** The code every quote is refused with; null to price. */
    private ?RefusalCode $refusing = null;

    /** @var array<string, list<PriceAdjustment>> The adjustments of a thing's line, by the thing's public id. */
    private array $adjustments = [];

    /** @var array<string, list<LineTax>> The taxes on a thing's line, by the thing's public id. */
    private array $taxes = [];

    /**
     * Refuse every quote from now on, as the price quote does.
     *
     * @param  RefusalCode  $code  `priceUnavailable`, `codeRefused` or `currencyRefused`.
     *
     * @throws \InvalidArgumentException For a code the contract does not name.
     */
    public function refuseWith(RefusalCode $code): void
    {
        if (! in_array($code, [RefusalCode::PriceUnavailable, RefusalCode::CodeRefused, RefusalCode::CurrencyRefused], true)) {
            throw new \InvalidArgumentException("A price quote is never refused with {$code->value}.");
        }
        $this->refusing = $code;
    }

    /**
     * Price a thing's line with these adjustments.
     *
     * @param  string  $forId  The public id of the thing.
     * @param  list<PriceAdjustment>  $adjustments  Its adjustments, in order.
     */
    public function adjust(string $forId, array $adjustments): void
    {
        $this->adjustments[$forId] = $adjustments;
    }

    /**
     * Put these taxes on a thing's line.
     *
     * @param  string  $forId  The public id of the thing.
     * @param  list<LineTax>  $taxes  Its taxes.
     */
    public function tax(string $forId, array $taxes): void
    {
        $this->taxes[$forId] = $taxes;
    }

    /**
     * Price each item as set, in the tax class the item names, if any.
     *
     * @param  PriceRequest  $request  What to price.
     * @return list<PricedLine>|Refusal
     */
    #[\Override]
    public function quote(PriceRequest $request): array|Refusal
    {
        $this->requests[] = $request;
        if ($this->refusing !== null) {
            return new Refusal($this->refusing, 'The price cannot be given.', 'The fake price quote refuses.');
        }
        $lines = [];
        foreach ($request->items as $position => $item) {
            $lines[] = $item->freeMonthReason !== null
                ? new PricedLine($item, (new FreeMonthRule)->adjust($item, $position, $request)->adjustments, [], $item->taxClassKey)
                : new PricedLine($item, $this->adjustments[$item->forId] ?? [], $this->taxes[$item->forId] ?? [], $item->taxClassKey);
        }

        return $lines;
    }
}
