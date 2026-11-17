<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The stand-in for the core's taker of delivery reports until the messages part binds its own (docs/design.md
 * section 14.1): it takes none, so a transport's incoming call that carries one fails and holds its record
 * on the webhook queue, to be replayed once reports are taken.
 */
final readonly class RefusingDeliveryReports implements DeliveryReports
{
    /**
     * Take none.
     *
     * @param  DeliveryReport  $report  The report.
     */
    #[\Override]
    public function record(DeliveryReport $report): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Delivery reports cannot be accepted yet.', 'Nothing takes delivery reports in this server yet.');
    }
}
