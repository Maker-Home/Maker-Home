<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

use App\Contracts\BilledRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Http\Resources\Items\IncludedWith;
use App\Http\Resources\Items\ItemSummary;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Items\IncludedWith as IncludedWithRow;
use App\Support\Items\RecurringItemView;
use App\Support\PublicId;

/**
 * A recurring item, as the API gives it (SVC-2, SVC-4, SVC-8, SVC-12, POR-20, PAY-18): who
 * holds it or gives it and who pays for it, the item, the term it is billed on and the amount of each term,
 * its unit, where it stands today,
 * the last day paid for and the next it falls due, whether its ending was asked for and when its unit was
 * found empty, who bills it, whether its first term was given without charge, what it is included with
 * where its latest term was given under an item's included units (SVC-11), the last day before it expires,
 * whether it may be renewed, and, but in a row of a list, whether the caller may end it and what renewing
 * it would charge them. It is its holder's
 * account, given only to a caller who may see that class of the holder (SEC-10); the payer is a reference,
 * given as every reference to a person is (SEC-10). The person it is billed to
 * is given it as their own, whether or not they still pay for the holder (SVC-8).
 */
#[Example(['id' => 'Bs5kD8tL', 'term' => 'monthly', 'state' => 'active', 'startedOn' => '2030-01-15', 'paidThrough' => '2030-06-14', 'nextDueOn' => '2030-06-15', 'endingAskedAt' => null, 'unitReleasedAt' => null, 'unitReleaseNote' => null, 'billedBy' => 'here', 'assignedWithoutCharge' => false, 'assignmentReason' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z', 'graceEndsOn' => '2030-06-21', 'renewable' => false])]
final readonly class RecurringItem implements BilledRecordResource
{
    /**
     * @param  PublicId  $id  The holding's id.
     * @param  Reference  $holder  Who holds it.
     * @param  ?Reference  $payer  Who pays for it: whoever pays for the holder's membership, or the holder.
     * @param  ItemSummary  $item  The item: its id, its name and whether it is a donation.
     * @param  PlanTerm  $term  The term it is billed on.
     * @param  Money  $amount  What each term costs before tax: the amount the giver chose, or its price as
     *                         it stands.
     * @param  ?RecurringItemUnit  $unit  The unit it hands out; null for an item with no numbered units.
     * @param  RecurringItemState  $state  Where it stands today.
     * @param  string  $startedOn  The day it began.
     * @param  ?string  $paidThrough  The last day paid for; null while its first charge is still unsettled.
     * @param  ?string  $nextDueOn  The next day it falls due; null where it renews no more, or nothing is paid yet.
     * @param  ?\DateTimeInterface  $endingAskedAt  When ending it was asked for, so it runs to the end of what is paid; null while it runs on.
     * @param  ?\DateTimeInterface  $unitReleasedAt  When its unit was found empty, which ended it; null while it was not.
     * @param  ?string  $unitReleaseNote  What was found in its unit and what became of it, as whoever confirmed
     *                                    it empty wrote it (SVC-15); null where nothing was written, or it was not.
     * @param  MembershipBiller  $billedBy  Who bills it: this system, or the store it was brought from until it is switched (MIG-28).
     * @param  bool  $assignedWithoutCharge  Whether an admin gave its first term without charge.
     * @param  ?string  $assignmentReason  Why it was given without charge, in the admin's words; null otherwise.
     * @param  \DateTimeInterface  $createdAt  When it was taken.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?IncludedWith  $includedWith  What it is included with, where its latest term was given under
     *                                       an item's included units; null where that term was paid, given
     *                                       without charge or brought.
     * @param  ?string  $graceEndsOn  The last day before it expires: its last paid day and its item's grace;
     *                                null while nothing is paid yet.
     * @param  bool  $renewable  Whether it may be renewed: it is in grace or expired, so it was not undone,
     *                           not asked to end and its unit not found empty, and no line of it is still open.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('person')] public Reference $holder,
        #[Visibility(VisibilityClass::Account)] #[Derived] #[References('person')] public ?Reference $payer,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ItemSummary $item,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PlanTerm $term,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?RecurringItemUnit $unit,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public RecurringItemState $state,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $startedOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] #[Derived] public ?string $paidThrough,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] #[Derived] public ?string $nextDueOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $endingAskedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $unitReleasedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?string $unitReleaseNote,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public MembershipBiller $billedBy,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public bool $assignedWithoutCharge,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?string $assignmentReason,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $updatedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public ?IncludedWith $includedWith,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] #[Derived] public ?string $graceEndsOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public bool $renewable,
        /** @var RecurringItemYours What it is to the caller: whether they may end it, and what renewing it would charge them. Given wherever the holding is answered but in a row of a list. */
        #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[Derived] public ?RecurringItemYours $yours = null,
    ) {}

    /**
     * The answer for a holding, as it stands on a day.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $today  Today, `Y-m-d`.
     * @param  ?IncludedWithRow  $includedWith  What it is included with; null where it is not included.
     * @param  bool  $lineOpen  Whether a line of it is still open.
     * @param  ?RecurringItemYours  $yours  What it is to the caller; null for a row of a list, which leaves it out.
     */
    public static function of(RecurringItemView $view, string $today, ?IncludedWithRow $includedWith, bool $lineOpen, ?RecurringItemYours $yours = null): self
    {
        $holding = $view->holding;

        return new self(
            $holding->publicId(),
            Reference::of($view->holder),
            Reference::of($view->payer),
            ItemSummary::of($view->item),
            $view->term->recurringTerm(),
            Money::of($view->amount()),
            $view->unit === null ? null : RecurringItemUnit::of($view->unit),
            $view->stateOn($today),
            $holding->started_on,
            $view->details->paidThrough,
            $view->details->nextDueOn(),
            $holding->ending_asked_at,
            $view->release?->confirmed_at,
            $view->release?->note,
            $holding->billed_by,
            $holding->assigned_without_charge,
            $holding->assignment_reason,
            $holding->created_at,
            $holding->updated_at,
            $includedWith === null ? null : IncludedWith::of($includedWith),
            $view->details->graceEndsOn(),
            $view->details->renewableOn($today, $lineOpen),
            $yours,
        );
    }

    /**
     * The person it belongs to: its holder.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->holder->id;
    }

    /**
     * The person it is billed to: its own payer.
     */
    #[\Override]
    public function payerId(): ?PublicId
    {
        return $this->payer?->id;
    }
}
