<?php

declare(strict_types=1);

namespace App\Http\Resources\ServiceHoldings;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Services\ServiceHoldingState;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Format;
use App\Support\PublicId;
use App\Support\Services\ServiceHoldingView;

/**
 * A holding of an extra service, as the API gives it (docs/design.md SVC-2, SVC-4, SVC-8, SVC-12): who
 * holds it and who pays for it, the service and the term it is billed on, its unit, where it stands today,
 * the last day paid for and the next it falls due, whether its ending was asked for and when its unit was
 * found empty, who bills it, and whether its first term was given without charge. It is its holder's
 * account, given only to a caller who may see that class of the holder (SEC-10); the payer is named only to
 * a caller who may see the payer's name, and left out for any other (R129).
 */
final readonly class ServiceHolding implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The holding's id.
     * @param  PersonSummary  $holder  Who holds it.
     * @param  ?PersonSummary  $payer  Who pays for it: whoever pays for the holder's membership, or the holder.
     * @param  PublicId  $serviceId  The service.
     * @param  string  $serviceName  The service's name.
     * @param  PlanTerm  $term  The term it is billed on.
     * @param  ?ServiceHoldingUnit  $unit  The unit it hands out; null for a service with no numbered units.
     * @param  ServiceHoldingState  $state  Where it stands today.
     * @param  string  $startedOn  The day it began.
     * @param  ?string  $paidThrough  The last day paid for; null while its first charge is not yet settled.
     * @param  ?string  $nextDueOn  The next day it falls due; null where it renews no more, or nothing is paid yet.
     * @param  ?\DateTimeInterface  $endingAskedAt  When ending it was asked for, so it runs to the end of what is paid; null while it runs on.
     * @param  ?\DateTimeInterface  $unitReleasedAt  When its unit was found empty, which ended it; null while it was not.
     * @param  MembershipBiller  $billedBy  Who bills it: this system, or the store it was brought from until it is switched (MIG-28).
     * @param  bool  $assignedWithoutCharge  Whether an admin gave its first term without charge.
     * @param  ?string  $assignmentReason  Why it was given without charge, in the admin's words; null otherwise.
     * @param  \DateTimeInterface  $createdAt  When it was taken.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PersonSummary $holder,
        #[Visibility(VisibilityClass::Account)] public ?PersonSummary $payer,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $serviceId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public string $serviceName,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PlanTerm $term,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?ServiceHoldingUnit $unit,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ServiceHoldingState $state,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $startedOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $paidThrough,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $nextDueOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $endingAskedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $unitReleasedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public MembershipBiller $billedBy,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public bool $assignedWithoutCharge,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?string $assignmentReason,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a holding read whole, as it stands on a day.
     *
     * @param  ServiceHoldingView  $view  The holding.
     * @param  string  $today  Today, `Y-m-d`.
     */
    public static function of(ServiceHoldingView $view, string $today): self
    {
        $holding = $view->holding;

        return new self(
            $holding->publicId(),
            PersonSummary::of($view->holder),
            PersonSummary::of($view->payer),
            $view->service->publicId(),
            $view->service->name,
            $view->term->term,
            $view->unit === null ? null : ServiceHoldingUnit::of($view->unit),
            $view->stateOn($today),
            $holding->started_on,
            $view->facts->paidThrough,
            $view->facts->nextDueOn(),
            $holding->ending_asked_at,
            $view->release?->confirmed_at,
            $holding->billed_by,
            $holding->assigned_without_charge,
            $holding->assignment_reason,
            $holding->created_at,
            $holding->updated_at,
        );
    }

    /**
     * The person it belongs to: its holder.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->holder->id;
    }
}
