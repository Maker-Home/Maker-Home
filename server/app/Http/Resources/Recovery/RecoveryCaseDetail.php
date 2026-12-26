<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Enums\Recovery\RecoveryCaseState;
use App\Enums\Recovery\RecoveryCause;
use App\Http\Resources\Memberships\MembershipGraceExtension;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\Memberships\GraceExtensionView;
use App\Support\PublicId;
use App\Support\Recovery\RecoveryCaseLineView;
use App\Support\Recovery\RecoveryCaseView;
use App\Support\Recovery\RecoveryFollowUp;

/**
 * A case of a failed payment, as the API gives it (PAY-21, PAY-22, PAY-24, PAY-26, PAY-35):
 * what it is for and what that is, why it opened, where it stands now, what it still owes, the day it was
 * due, and the day its next retry is due. Where it stands is worked out when it is read. A client shows a
 * banner while one is open, and the page its link opens pays the invoices it names. Every field is the
 * payer's money (PRM-15), and the payer is named whole.
 *
 * Its lines and its charges are given by its read alone. For the admins who follow it through it also
 * says what comes next, when its link was last opened, when the newest message about it was made, when a
 * personal contact was last logged, the hold in force, and for a case of a membership's term the last day
 * of its grace and an admin's extension of it: each is what admins record about the payer for their own
 * work, so the payer is not given it, nor the admin's reason for a hold, an extension or a closing.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'membershipTerm', 'forId' => 'Wd8fJ5kE', 'words' => 'Individual membership, one month', 'cause' => 'tryAgainLater', 'state' => 'retrying', 'openedAt' => '2030-05-04T18:30:00Z', 'dueOn' => '2030-05-04', 'nextRetryOn' => '2030-05-07', 'held' => false, 'closedAt' => null, 'linkOpenedAt' => null, 'lastMessageAt' => null, 'lastContactAt' => null, 'graceEndsOn' => '2030-05-04', 'includable' => ['messages'], 'includeWaiting' => []])]
final readonly class RecoveryCaseDetail implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The case's id.
     * @param  Reference  $payer  Who pays for the thing.
     * @param  InvoiceLineType  $type  The type of the thing's lines.
     * @param  PublicId  $forId  The thing: the membership, the holding, the donation.
     * @param  string  $words  What its first line says, which names what is affected.
     * @param  RecoveryCause  $cause  Why it opened, which picks what is done.
     * @param  RecoveryCaseState  $state  Where it stands now. Derived.
     * @param  \DateTimeInterface  $openedAt  When it opened.
     * @param  string  $dueOn  The day its first line was due, in the organization's time zone, which a client counts the days overdue from.
     * @param  Money  $owed  What its lines still owe together. Derived.
     * @param  ?list<RecoveryCaseLine>  $lines  Its lines, in the order they were added. Given by the read alone. Derived.
     * @param  ?list<RecoveryCaseCharge>  $charges  The charge that failed and every charge since that pays its lines, the oldest first. Given by the read alone. Derived.
     * @param  ?string  $nextRetryOn  The day its next retry is due, in the organization's time zone; null where none is to come. Derived.
     * @param  bool  $held  Whether an admin's hold of its messages and retries is in force.
     * @param  ?\DateTimeInterface  $closedAt  When an admin closed it; null where none did.
     * @param  ?RecoveryCaseNextStep  $nextStep  What comes next for it while it is open: the day the payer promised to pay by, the schedule's retry, the next message, or the day for a personal contact, which stays until one is logged; null for a case that is not open or with nothing to come. Derived.
     * @param  ?\DateTimeInterface  $linkOpenedAt  When a link of it was last opened; null where none was. Whether a message was read is not known, so the link is what tells (PAY-26). Derived.
     * @param  ?\DateTimeInterface  $lastMessageAt  When the newest message about it was made; null where none was. Derived.
     * @param  ?\DateTimeInterface  $lastContactAt  When a personal contact with the payer was last logged; null where none was. Derived.
     * @param  ?RecoveryCaseHold  $hold  The admin's hold in force; null where none is.
     * @param  ?string  $graceEndsOn  For a case of a membership's term, the last day of the membership's grace as it stands today, in the organization's time zone: the plan's grace from its last paid day, or an admin's extension where that runs later. Null for any other case, and for a membership not past its last paid day. Derived.
     * @param  ?MembershipGraceExtension  $graceExtension  For a case of a membership's term, an admin's extension of the membership's grace in force today; null where none is, and for any other case. Derived.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<RecoveryCaseInclude>  $includable  Every include this caller may be given for this case, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<RecoveryCaseInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public InvoiceLineType $type,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $forId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public string $words,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public RecoveryCause $cause,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public RecoveryCaseState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $openedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $dueOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public Money $owed,
        /** @var list<RecoveryCaseLine> */
        #[Visibility(VisibilityClass::Money)] #[ReadAlone] #[Derived] public ?array $lines,
        /** @var list<RecoveryCaseCharge> */
        #[Visibility(VisibilityClass::Money)] #[ReadAlone] #[Derived] public ?array $charges,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] #[Derived] public ?string $nextRetryOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public bool $held,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $closedAt,
        #[Visibility(VisibilityClass::Admin)] #[Derived] public ?RecoveryCaseNextStep $nextStep,
        #[Visibility(VisibilityClass::Admin)] #[Derived] public ?\DateTimeInterface $linkOpenedAt,
        #[Visibility(VisibilityClass::Admin)] #[Derived] public ?\DateTimeInterface $lastMessageAt,
        #[Visibility(VisibilityClass::Admin)] #[Derived] public ?\DateTimeInterface $lastContactAt,
        #[Visibility(VisibilityClass::Admin)] public ?RecoveryCaseHold $hold,
        #[Visibility(VisibilityClass::Admin)] #[Format(StringFormat::Date)] #[Derived] public ?string $graceEndsOn,
        #[Visibility(VisibilityClass::Admin)] #[Derived] public ?MembershipGraceExtension $graceExtension,
        /** @var array<string, object> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(RecoveryCaseInclude::class)] public ?array $included = null,
        /** @var list<RecoveryCaseInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(RecoveryCaseInclude::class)] public ?array $includable = null,
        /** @var list<RecoveryCaseInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(RecoveryCaseInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The answer for a case as read: whole, or as a row of a list, which leaves out what its read alone
     * gives.
     *
     * @param  RecoveryCaseView  $view  The case as it stands.
     * @param  RecoveryFollowUp  $followUp  How it is followed through.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of the admin who holds it.
     * @param  bool  $whole  Whether it is answered whole, as its read gives it.
     * @param  ?Included  $included  What the read gives beside the case for the includes named; null where the call sent no `include`.
     * @param  ?string  $graceEndsOn  For a case of a membership's term, the last day of its grace today; null otherwise.
     * @param  ?GraceExtensionView  $graceExtension  For a case of a membership's term, the extension of its grace in force today; null otherwise.
     *
     * @throws \LogicException For a thing whose id is not a public id, which a case never names.
     */
    public static function of(RecoveryCaseView $view, RecoveryFollowUp $followUp, \Closure $mentionGiven, bool $whole, ?Included $included = null, ?string $graceEndsOn = null, ?GraceExtensionView $graceExtension = null): self
    {
        $case = $view->case;
        $forId = PublicId::fromText($case->for_record);
        if (! $forId instanceof PublicId) {
            throw new \LogicException('A case is for a thing with a public id.');
        }
        $heldBy = $followUp->heldBy;
        $includable = $included === null ? null : self::caseIncludes($included->includable);
        $waiting = $included === null ? null : self::caseIncludes($included->waiting);

        return new self(
            $case->publicId(),
            Reference::of($view->payer),
            $case->type,
            $forId,
            $view->words,
            $case->cause,
            $view->status,
            $case->opened_at,
            $view->dueOn,
            new Money($view->owed(), $view->currency),
            $whole ? array_map(static fn (RecoveryCaseLineView $line): RecoveryCaseLine => RecoveryCaseLine::of($line, $view->currency), $view->lines) : null,
            $whole ? array_map(RecoveryCaseCharge::of(...), $view->charges) : null,
            $view->nextRetryOn,
            $view->hold !== null,
            $view->closure?->closed_at,
            $followUp->nextStep === null ? null : RecoveryCaseNextStep::of($followUp->nextStep),
            $followUp->linkOpenedAt,
            $followUp->lastMessageAt,
            $followUp->lastContactAt,
            $view->hold === null ? null : RecoveryCaseHold::of($view->hold, $heldBy !== null && $mentionGiven($heldBy) ? $heldBy : null, $followUp->heldByKey),
            $graceEndsOn,
            $graceExtension === null ? null : MembershipGraceExtension::of($graceExtension, $view->payer->publicId()),
            $included?->values,
            $includable,
            $waiting,
        );
    }

    /**
     * The includes of a case among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<RecoveryCaseInclude>
     */
    private static function caseIncludes(array $names): array
    {
        $includes = [];
        foreach ($names as $name) {
            if ($name instanceof RecoveryCaseInclude) {
                $includes[] = $name;
            }
        }

        return $includes;
    }

    /**
     * The person whose money it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
