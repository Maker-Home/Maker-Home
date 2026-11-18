<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;

/**
 * A registration canceled (docs/design.md EVT-7, PAY-10, CERT-5): the registration, the refund its cancel
 * ordered, none where nothing was paid or the terms give nothing back, and the later registrations that
 * rested on it and were canceled with it, each with its own.
 */
final readonly class RegistrationCanceled
{
    /**
     * @param  Registration  $registration  The registration, canceled.
     * @param  ?RefundOrder  $refund  The refund ordered; null for none.
     * @param  list<RegistrationCanceled>  $withIt  The later registrations canceled with it, each class's first meeting first; empty for none.
     */
    public function __construct(
        public Registration $registration,
        public ?RefundOrder $refund,
        public array $withIt = [],
    ) {}
}
