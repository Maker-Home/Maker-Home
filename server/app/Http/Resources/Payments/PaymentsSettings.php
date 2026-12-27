<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Http\Resources\Settings\Setting;
use App\Support\Contract\AtMost;

/**
 * The payment settings, as the API gives them (PAY-4, PAY-10, ADM-18): the matrix of what
 * each payment plugin that is on is used for, and which payment plugin refunds each import source's
 * payments, each with the setting it is saved to and that setting's version tag, so a client works out
 * nothing.
 */
final readonly class PaymentsSettings
{
    /**
     * @param  Setting  $uses  The setting the matrix is saved to, replaced whole with setSetting.
     * @param  list<PaymentsSettingsPlugin>  $plugins  A row for each payment plugin that is on, in name order.
     * @param  Setting  $importedPayments  The setting that names the plugin for each import source, changed one source at a time with changeSetting.
     * @param  list<PaymentsSettingsSource>  $sources  Each installed import source, in name order.
     */
    public function __construct(
        public Setting $uses,
        #[AtMost(AtMost::MOST_IN_RECORD)] public array $plugins,
        public Setting $importedPayments,
        #[AtMost(AtMost::MOST_IN_RECORD)] public array $sources,
    ) {}
}
