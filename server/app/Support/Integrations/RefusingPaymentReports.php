<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Seams\SeamDefault;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The stand-in for the core's taker of payment reports until the part that takes them binds its own
 * (docs/design.md section 8.2): it takes none, so a payment provider's incoming call that carries one
 * fails and holds its record on the webhook queue, to be replayed once reports are taken. It carries the
 * mark of a seam's default, so `mh seams waiting` names it while it serves.
 */
final readonly class RefusingPaymentReports implements PaymentReports, SeamDefault
{
    /**
     * Take none.
     *
     * @param  InstalledProvider  $provider  The provider whose call carried it.
     * @param  PaymentReport  $report  The report.
     */
    #[\Override]
    public function record(InstalledProvider $provider, PaymentReport $report): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Payment reports cannot be taken yet.', 'Nothing takes payment reports in this server yet.');
    }
}
