<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Support\Ledger\PricedLine;

/**
 * A price quote for a test: every thing to bill at its list price, with no adjustment and no tax. Each
 * request it was asked is kept.
 */
final class FakePriceQuotes implements PriceQuotes
{
    /** @var list<PriceRequest> Each request, in order. */
    public array $requests = [];

    /**
     * Price each item at face value.
     *
     * @param  PriceRequest  $request  What to price.
     * @return list<PricedLine>
     */
    #[\Override]
    public function quote(PriceRequest $request): array
    {
        $this->requests[] = $request;
        $lines = [];
        foreach ($request->items as $item) {
            $lines[] = new PricedLine($item);
        }

        return $lines;
    }
}
