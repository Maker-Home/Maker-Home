<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;

/**
 * A registration canceled (docs/design.md EVT-7, PAY-10): the registration, and the refund its cancel
 * ordered; none where nothing was paid or the terms give nothing back.
 */
final readonly class RegistrationCanceled
{
    /**
     * @param  Registration  $registration  The registration, canceled.
     * @param  ?RefundOrder  $refund  The refund ordered; null for none.
     */
    public function __construct(
        public Registration $registration,
        public ?RefundOrder $refund,
    ) {}
}
