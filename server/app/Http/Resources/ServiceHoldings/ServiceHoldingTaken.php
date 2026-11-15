<?php

declare(strict_types=1);

namespace App\Http\Resources\ServiceHoldings;

use App\Http\Resources\Payments\PaymentsCharge;

/**
 * A take of an extra service, as the API gives it (docs/design.md SVC-2, SVC-3, PAY-16): the holding, and
 * the charge ordered for its first part of a term, not yet settled, which the client reads until it is;
 * none where it was priced at nothing or given without charge. Should the charge fail or be dropped, the
 * take is undone and the holding ends.
 */
final readonly class ServiceHoldingTaken
{
    /**
     * @param  ServiceHolding  $holding  The holding.
     * @param  ?PaymentsCharge  $charge  The charge ordered for it; null for none.
     */
    public function __construct(
        public ServiceHolding $holding,
        public ?PaymentsCharge $charge,
    ) {}
}
