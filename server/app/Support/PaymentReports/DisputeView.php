<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Enums\Integrations\PaymentDisputeStatus;
use App\Http\Resources\PaymentReports\PaymentReportsDisputeEvent;
use App\Http\Resources\PaymentReports\PaymentReportsDisputeNote;
use App\Models\PaymentReports\Dispute;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * A dispute as it is read (docs/design.md PAY-11): the dispute, its payer, its charge and payment, where it
 * stands now, every report of it and its notes.
 */
final readonly class DisputeView
{
    /**
     * @param  Dispute  $dispute  The dispute.
     * @param  Person  $payer  The payer who disputed.
     * @param  PublicId  $chargeId  The charge disputed.
     * @param  ?PublicId  $paymentId  The payment it made; null where none was recorded.
     * @param  PaymentDisputeStatus  $status  Where it stands now.
     * @param  list<PaymentReportsDisputeEvent>  $events  Every report of it, the oldest first.
     * @param  list<PaymentReportsDisputeNote>  $notes  The notes, the oldest first.
     */
    public function __construct(
        public Dispute $dispute,
        public Person $payer,
        public PublicId $chargeId,
        public ?PublicId $paymentId,
        public PaymentDisputeStatus $status,
        public array $events,
        public array $notes,
    ) {}
}
