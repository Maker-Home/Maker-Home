<?php

declare(strict_types=1);

namespace Providers\SesEmail\Tests;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The core's taker of delivery reports, in memory, as its contract says: it keeps each report once, so a
 * report taken twice has no further effect; and it can be told to refuse, as the core does when it
 * cannot take one now.
 */
final class RecordingDeliveryReports implements DeliveryReports
{
    /** @var array<string, DeliveryReport> The reports, by the message, the kind and the address. */
    public array $reports = [];

    /** How many times it was handed a report, repeats included. */
    public int $handed = 0;

    /** Whether it refuses every report. */
    public bool $refusing = false;

    /**
     * Take one report.
     *
     * @param  DeliveryReport  $report  The report.
     */
    #[\Override]
    public function record(DeliveryReport $report): true|Refusal
    {
        $this->handed++;
        if ($this->refusing) {
            return new Refusal(RefusalCode::Unavailable, 'Delivery reports cannot be taken now.', 'The test refuses reports.');
        }
        $this->reports[$report->providerMessageId."\n".$report->kind->value."\n".$report->address] = $report;

        return true;
    }
}
