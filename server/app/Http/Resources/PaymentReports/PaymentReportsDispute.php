<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\PaymentReports\DisputeInclude;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PaymentReports\DisputeView;
use App\Support\PublicId;

/**
 * A payer's dispute of a charge with their bank, as the API gives it (PAY-11): the charge
 * and the payment it disputes, where it stands, which is its newest report by the payment company's own
 * time, and every report. The notes admins wrote are an include of its read. Nothing was done to the member. It is
 * the payer's money (PRM-15). The payer is a reference, given as every reference to a person is (SEC-10).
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
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<DisputeInclude>  $includable  Every include this caller may be given for this dispute, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<DisputeInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[Derived] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $chargeId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $paymentId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PaymentDisputeState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $recordedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $events,
        /** @var array<string, object> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(DisputeInclude::class)] public ?array $included = null,
        /** @var list<DisputeInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(DisputeInclude::class)] public ?array $includable = null,
        /** @var list<DisputeInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(DisputeInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The dispute with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::disputeIncludes($included->includable),
            'includeWaiting' => self::disputeIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a dispute among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<DisputeInclude>
     */
    private static function disputeIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof DisputeInclude));
    }

    /**
     * The answer for a dispute, as read.
     *
     * @param  DisputeView  $view  The dispute with its payer and its reports.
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
        );
    }

    /** The payer who disputed. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
