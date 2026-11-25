<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PaymentReports;

use App\Http\Resources\PaymentReports\PaymentReportsDispute;
use App\Models\PaymentReports\Dispute;
use App\Services\PaymentReports\Disputes;

/**
 * Read one dispute (docs/design.md PAY-11): the charge and payment it is about, where it stands, every
 * report of it and the notes. It names its payer whole, so a payer the caller may not be given is refused,
 * as an id that names nothing is (R129), and the notes, which name admins, only to a caller who sees the admin
 * class of that payer.
 */
final readonly class ReadDispute
{
    /**
     * @param  Disputes  $disputes  The dispute as read.
     */
    public function __construct(private Disputes $disputes) {}

    /**
     * The dispute.
     *
     * @param  Dispute  $disputeId  The dispute the path named.
     */
    public function __invoke(Dispute $disputeId): PaymentReportsDispute
    {
        return PaymentReportsDispute::of($this->disputes->view($disputeId));
    }
}
