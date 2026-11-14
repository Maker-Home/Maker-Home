<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Seams\SeamDefault;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The price quote until the pricing part binds its own (docs/design.md INT-10, D103): nothing is priced,
 * so nothing is charged at a price no rule worked out.
 */
final readonly class RefusingPriceQuotes implements PriceQuotes, SeamDefault
{
    /**
     * Price nothing.
     *
     * @param  PriceRequest  $request  What would be priced.
     */
    #[\Override]
    public function quote(PriceRequest $request): Refusal
    {
        return new Refusal(RefusalCode::PriceUnavailable, 'The price cannot be worked out now, so nothing is charged.', 'Nothing prices things to bill in this server yet.');
    }
}
