<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentDisputeState;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PaymentReports\DisputeView;
use App\Support\PublicId;

/**
 * A payer's dispute of a charge with their bank, as the API gives it (PAY-11): the charge
 * and the payment it disputes, where it stands, which is its newest report by the payment company's own
 * time, every report, and the notes admins wrote. Nothing was done to the member. It is the payer's money
 * (PRM-15), and the notes, which name the admins who wrote them, are the admin class (SEC-10). The payer is
 * a reference, given as every reference to a person is (SEC-10).
 */
#[Example(['id' => 'Bs5kD8tL', 'chargeId' => 'Wd8fJ5kE', 'paymentId' => null, 'state' => 'opened', 'recordedAt' => '2030-05-04T18:30:00Z'])]
final readonly class PaymentReportsDispute implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The dispute's id.
     * @param  Reference  $payer  The payer who disputed, named whole.
     * @param  PublicId  $chargeId  The charge disputed.
     * @param  ?PublicId  $paymentId  The payment that charge made; null where none was recorded.
     * @param  PaymentDisputeState  $state  Where it stands now.
     * @param  \DateTimeInterface  $recordedAt  When it was first recorded here.
     * @param  list<PaymentReportsDisputeEvent>  $events  Every report of it, the oldest first.
     * @param  list<PaymentReportsDisputeNote>  $notes  The notes, the oldest first.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[Derived] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $chargeId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $paymentId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PaymentDisputeState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $recordedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $events,
        #[Visibility(VisibilityClass::Admin)] public array $notes,
    ) {}

    /**
     * The answer for a dispute, as read.
     *
     * @param  DisputeView  $view  The dispute with its payer, its reports and its notes.
     */
    public static function of(DisputeView $view): self
    {
        return new self(
            $view->dispute->publicId(),
            Reference::of($view->payer),
            $view->chargeId,
            $view->paymentId,
            $view->state,
            $view->dispute->created_at,
            $view->events,
            $view->notes,
        );
    }

    /** The payer who disputed. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
