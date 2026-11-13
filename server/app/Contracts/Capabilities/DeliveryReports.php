<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * Where a transport hands the bounces and complaints it hears of (docs/design.md section 14.1, MSG-6).
 * The core implements it, and decides what a report means for the address and the person: the transport
 * only reports. A transport that reports deliveries takes it by its constructor.
 */
interface DeliveryReports
{
    /**
     * Take one report. Taking the same report twice has no further effect.
     *
     * @param  DeliveryReport  $report  The report.
     * @return true|Refusal A refusal with code `unavailable` when the core cannot take it now.
     */
    public function record(DeliveryReport $report): true|Refusal;
}
