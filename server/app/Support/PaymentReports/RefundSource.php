<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Models\Payments\Charge;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;

/**
 * Where a refund of a payment goes back through (docs/design.md PAY-10, PAY-50, D217): the plugin that
 * gives it back, the charge here that took the payment, or none for a payment that the import brought,
 * the payment company's own id for the charge, and what the charge took.
 */
final readonly class RefundSource
{
    /**
     * @param  InstalledPlugin  $plugin  The plugin that gives it back, as installed.
     * @param  int  $pluginRecordId  The row key of its record.
     * @param  ?Charge  $charge  The charge here that took the payment; null for a payment that the import brought.
     * @param  string  $providerReference  The payment company's own id for the charge.
     * @param  Money  $charged  What the charge took.
     */
    public function __construct(
        public InstalledPlugin $plugin,
        public int $pluginRecordId,
        public ?Charge $charge,
        public string $providerReference,
        public Money $charged,
    ) {}
}
