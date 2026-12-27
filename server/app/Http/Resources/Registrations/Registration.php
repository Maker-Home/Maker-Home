<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\BilledRecordResource;
use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Registrations\RegistrationInclude;
use App\Enums\Sessions\Attendance;
use App\Enums\Sessions\RegistrationState;
use App\Enums\Sessions\SessionPriceFor;
use App\Http\Resources\Calendar\SessionToSign;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Programs\ProgramLink;
use App\Http\Resources\Reference;
use App\Http\Resources\Sessions\SessionLink;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\Documents\AttachedDocuments;
use App\Services\Items\ListedItems;
use App\Services\Programs\ProgramCertifications;
use App\Services\Sessions\PricingLevels;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A registration for a session, as the API gives it (EVT-3, EVT-7, POR-8): the session and when it starts,
 * the person and who registered them, a person or an integration key, where it stands, whether it may be
 * canceled now and until when, until when a cancel gives back everything, the price the seat was given and
 * whether as a member's or a nonmember's, the invoice it is on, its moments, whether the person attended and
 * completed it, or did not complete it, with the instructor's note to a caller who sees who is registered
 * (EVT-10), what it rests on and what rests on it (CERT-5), and, for a no-show, where it stands on the
 * no-show policy's ladder and why an admin excused it (EVT-21). It is its person's record, given only to a
 * caller who may see that person's name (SEC-10); the price and the invoice only to one who may see their
 * money, as is what is owed back of one canceled with its session and not refunded yet, who registered them
 * only to one who may see that person, and the integration key that registered them only to one who may
 * see integration keys. Where a person registered and paid it for someone else, it is billed to them, so
 * they are given it as their own, whether or not they are related to its person now (PRM-15, EVT-3), and
 * nothing else of that person.
 */
#[Example(['id' => 'Bs5kD8tL', 'sessionStartsAt' => '2030-05-11T18:00:00Z', 'state' => 'confirmed', 'priceFor' => 'member', 'invoiceId' => 'Zr2gY6nB', 'withoutCharge' => false, 'reason' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'confirmedAt' => '2030-05-04T18:31:00Z', 'canceledAt' => null, 'cancelReason' => null, 'mayCancel' => true, 'mayCancelUntil' => '2030-05-11T18:00:00Z', 'fullRefundUntil' => '2030-05-10T18:00:00Z', 'guestCount' => 0, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null, 'completionNote' => null, 'mayChangePricingLevel' => true, 'pricingLevelChangeUntil' => '2030-05-10T18:00:00Z', 'itemIds' => ['Lt4wQ9zN'], 'materialsFeeKeptFrom' => '2030-05-10T18:00:00Z', 'mayMessage' => true, 'mayMessageUntil' => '2030-05-12T18:00:00Z', 'messageCount' => 2, 'includable' => ['messages'], 'includeWaiting' => []])]
final readonly class Registration implements BilledRecordResource, ShownForRecord
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  Reference  $session  The session.
     * @param  \DateTimeInterface  $sessionStartsAt  When its session starts, the moment until which it may be canceled.
     * @param  ?Reference  $person  Who is registered. Null to the link that manages it while the address its confirmation went to is not proven, so a mistyped address learns no name.
     * @param  ?Reference  $registeredBy  Who registered them: the person, their guardian or an admin; null where an integration key did.
     * @param  ?Reference  $registeredByIntegrationKey  The integration key that registered them, where a key did; null where a person did.
     * @param  RegistrationState  $state  Where it stands: awaiting payment, confirmed or canceled.
     * @param  SessionPriceFor  $priceFor  Whether the seat was priced as a member's or a nonmember's.
     * @param  ?Money  $price  The seat's price they were given, before any discount and tax; nothing for one given at no charge.
     * @param  ?PublicId  $invoiceId  The invoice the seat is on; null for one with nothing to pay.
     * @param  bool  $withoutCharge  Whether an admin gave it at no charge.
     * @param  ?string  $reason  Why an admin registered the person, in the admin's words; null for one a person made.
     * @param  \DateTimeInterface  $createdAt  When it was made, which took its seat.
     * @param  ?\DateTimeInterface  $confirmedAt  When nothing was left to pay for it; null while something is.
     * @param  ?\DateTimeInterface  $canceledAt  When it was canceled, which freed its seat; null while it stands.
     * @param  ?string  $cancelReason  Why it was canceled, in plain words; null while it stands.
     * @param  bool  $mayCancel  Whether its person, their guardian or its link may cancel it now: it is not
     *                           canceled and its session has not started.
     * @param  \DateTimeInterface  $mayCancelUntil  When its session starts, after which only an admin cancels it.
     * @param  ?\DateTimeInterface  $fullRefundUntil  Until when a cancel of it gives back everything: its session's deadline, or the start where the session moved after its seat was taken (EVT-8); null for one canceled.
     * @param  int  $guestCount  How many guests the person brings, each taking a seat and none named.
     * @param  ?\DateTimeInterface  $passIssuedAt  When the session pass that works was last issued, for a seat priced as a nonmember's; null where it has no working pass.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were checked in; null for never.
     * @param  ?Attendance  $attendance  Attended once checked in; a no-show once attendance is submitted, where not checked in and not canceled before the cancellation deadline; null otherwise.
     * @param  ?\DateTimeInterface  $completedAt  When they were marked completed, once the session's attendance is submitted; null before that, and for one not marked.
     * @param  ?\DateTimeInterface  $notCompletedAt  When they were marked Did not complete, once the session's attendance is submitted: they came and did not finish, and are granted nothing (EVT-10); null before that, and for one not so marked.
     * @param  ?string  $completionNote  Why they did not complete it, and what is left to do, in the instructor's words, once it is marked; null for one not so marked. Given to a caller who sees who is registered for the session, and never to its person.
     * @param  list<RegistrationRestsOn>  $restsOn  For each certification its session requires that its person does not hold yet and has on its way, the earlier registration that gives it (CERT-5); empty where it rests on nothing.
     * @param  list<LinkedRegistration>  $linked  The registrations of the same person that a cancel of it cancels with it, the earliest session first: those that rest on it, down the chain, and each earlier one it rests on that nothing else of theirs would (CERT-5, EVT-7); empty where none is, and for a caller who reaches it only as the person who registered it.
     * @param  ?RegistrationNoShow  $noShow  Where it stands on the no-show policy's ladder (EVT-21): whether it counts, its step, and when it was acknowledged and excused. Null unless attendance is noShow.
     * @param  ?NoShowExcuse  $noShowExcuse  Why an admin excused it as a no-show, and who did; null where it is not excused. Given to its person, a guardian reading for them, and a caller who reads blocks from registering for that person.
     * @param  ?Money  $refundOwed  For one canceled with its session, or after it, what was paid for it and is not refunded yet: the treasurer refunds it (EVT-8). Null where nothing is owed back, a refund under way included. Given only to a caller who may see the person's money.
     * @param  PublicId  $personId  Who is registered, whose record it is, whether named or not.
     * @param  ?RegistrationRecord  $record  The registration the permission of a field shown with one is asked of; null where the caller is to be given none of them.
     * @param  ?Reference  $program  The program of its session, by its id and name: given by the list of a person's registrations, beside the program's documents and under the same rule; null in every other answer (CNT-7).
     * @param  ?list<DocumentSummary>  $documents  The documents its session's program carries, such as a handout, that the caller may read, in the program's order: given by the list of a person's registrations, and empty where there are none; null in every other answer (CNT-7).
     * @param  ?list<SessionToSign>  $toSign  What its session asks its person to sign that they are not current in now, worked out at the moment of the answer: the agreements its place requires where it asks them, then each agreement its program asks, each by its document, its current version and that version's title, as the session's own `yours.toSign` gives them to the person. For a person under 18 a document is named while either their own part or a guardian's is missing. Given by the list of a person's registrations, and only to a caller who may read that person's agreements, as the read of them decides it: the person, their guardian, and a role that reads agreements; for one not canceled whose session has not ended, and empty for any other there and where nothing is left. Null to any other caller, and in every other answer (AGR-5, CNT-7).
     * @param  ?list<ProgramLink>  $programLinks  The links its session's program lists of its own, such as a video every session of it uses, in order, after the program's documents and before the session's own links: given exactly where and to whom `links` is given, by the same rule, and empty where there are none; null where `links` is (EVT-11).
     * @param  ?list<SessionLink>  $links  The links its session lists of its own, such as an instructor's slides or a video, in order: given by the list of a person's registrations, to a caller given the session's links, as the session's own answer gives them, and empty where there are none; null to any other caller, a person whose registration for it is canceled among them, and in every other answer (EVT-11).
     * @param  ?Reference  $pricingLevel  The pricing level it holds: the one it was registered as, which it keeps whatever later becomes of the level, until it is changed (EVT-43, EVT-44): given in every answer.
     * @param  bool  $mayChangePricingLevel  Whether the caller may change its pricing level now, by the one rule the change asks (EVT-44): its person, their guardian or whoever registered and paid for it until the time its session sets, where the session offers several levels and sets one; an admin who manages events, and an instructor of the session, until attendance is submitted. A list of a person's registrations answers it as the person would be answered.
     * @param  ?\DateTimeInterface  $pricingLevelChangeUntil  The moment after which its person changes its pricing level no more: the session's number of seconds before its start; null where no person may.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[References('session')] public Reference $session,
        #[AlwaysPresent] public \DateTimeInterface $sessionStartsAt,
        #[AlwaysPresent] #[References('person')] public ?Reference $person,
        #[References('person')] public ?Reference $registeredBy,
        #[References('integrationKey')] public ?Reference $registeredByIntegrationKey,
        #[AlwaysPresent] public RegistrationState $state,
        #[AlwaysPresent] public SessionPriceFor $priceFor,
        #[Visibility(VisibilityClass::Money)] public ?Money $price,
        #[Visibility(VisibilityClass::Money)] public ?PublicId $invoiceId,
        #[AlwaysPresent] public bool $withoutCharge,
        #[AlwaysPresent] public ?string $reason,
        #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[AlwaysPresent] public ?\DateTimeInterface $confirmedAt,
        #[AlwaysPresent] public ?\DateTimeInterface $canceledAt,
        #[AlwaysPresent] public ?string $cancelReason,
        #[AlwaysPresent] #[Derived] public bool $mayCancel,
        #[AlwaysPresent] #[Derived] public \DateTimeInterface $mayCancelUntil,
        #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $fullRefundUntil,
        #[AlwaysPresent] public int $guestCount,
        #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $passIssuedAt,
        #[AlwaysPresent] public ?\DateTimeInterface $checkedInAt,
        #[AlwaysPresent] public ?Attendance $attendance,
        #[AlwaysPresent] public ?\DateTimeInterface $completedAt,
        #[AlwaysPresent] public ?\DateTimeInterface $notCompletedAt,
        #[ShownWith(Permission::EventsRegistrationView)] public ?string $completionNote,
        #[AlwaysPresent] #[Derived] #[AtMost(ProgramCertifications::MOST_REQUIRED)] public array $restsOn,
        #[AlwaysPresent] #[Derived] public array $linked,
        #[AlwaysPresent] public ?RegistrationNoShow $noShow,
        #[ShownWith(Permission::EventsRegistrationBlockView, Permission::EventsRegistrationMineAcknowledgeNoShow)] public ?NoShowExcuse $noShowExcuse,
        #[Visibility(VisibilityClass::Money)] #[Derived] public ?Money $refundOwed,
        private PublicId $personId,
        private ?RegistrationRecord $record = null,
        #[References('program')] public ?Reference $program = null,
        #[AtMost(AttachedDocuments::MOST)] public ?array $documents = null,
        #[Derived] public ?array $toSign = null,
        #[AtMost(AtMost::MOST_IN_RECORD)] public ?array $links = null,
        #[AtMost(AtMost::MOST_IN_RECORD)] public ?array $programLinks = null,
        #[References('pricingLevel')] public ?Reference $pricingLevel = null,
        #[AlwaysPresent] #[Derived] public bool $mayChangePricingLevel = false,
        #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $pricingLevelChangeUntil = null,
        /** @var ?list<PricingLevelChangeOption> Each other level its session offers, with what a change to it costs or gives back now and whether it is sold out, in the session's order: given by the read alone, where the caller may change it now, and null otherwise. */
        #[ReadAlone] #[Derived] #[AtMost(PricingLevels::MOST)] public ?array $pricingLevelChanges = null,
        /** @var ?list<string> The ids of the Store items its session lists, in the order they are shown, those the Store does not show among them: its program's for a session (EVT-45). Given by the list of a person's registrations, and empty where there are none; null in every other answer. listItems kept to the session answers them. */
        #[AtMost(ListedItems::MOST)] public ?array $itemIds = null,
        /** @var ?\DateTimeInterface The moment from which a cancel of it gives back nothing of its materials fee, and the seat less the cancellation fee (EVT-7): the full-refund deadline, where its program keeps the fee. Null where a cancel at any moment gives the fee back as the seat: the session keeps no fee, the organization moved it after the seat was taken or canceled it, its level has no materials fee, or it was given at no charge. A canceled one keeps it, so the answer of its cancel says whether the fee was kept. */
        #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $materialsFeeKeptFrom = null,
        /** @var bool Whether its person's side may write to its session's instructors now (EVT-46): it is confirmed, its session names an instructor, and the session's time for messages, a set number of days after it ends, has not passed. False for a session that names no instructor. */
        #[AlwaysPresent] #[Derived] public bool $mayMessage = false,
        /** @var ?\DateTimeInterface When its session's time for messages ends, after which nobody writes about it; null for a session that names no instructor. */
        #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $mayMessageUntil = null,
        /** @var int How many messages there are about it, between its person's side and its session's instructors (EVT-46); 0 for none. */
        #[AlwaysPresent] #[Derived] public int $messageCount = 0,
        /** @var ?list<Reference> The areas its session is held in, each by its id and name, in the session's order (POR-15): given by the list of a person's registrations, wherever `documents` is given, and empty for a session held at no area or elsewhere; null in every other answer. */
        #[References('area')] #[AtMost(AtMost::MOST_IN_RECORD)] public ?array $areas = null,
        /** @var ?RegistrationSessionReview The review its person was asked for once its session's attendance was handed in, where its program asks for reviews (EVT-47): its id, where it stands, when it closes and whether its words may be quoted. Null where none was asked. Given to its person, the link that asks for it and an admin who views every review, and to nobody else, so its session's instructor is not told who answered. */
        #[ShownWith(Permission::EventsSessionReviewView, Permission::EventsSessionReviewMineView)] #[Derived] public ?RegistrationSessionReview $sessionReview = null,
        /** @var array<string, object> Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given. */
        #[IncludeDependent(RegistrationInclude::class)] public ?array $included = null,
        /** @var list<RegistrationInclude> Every include this caller may be given for this registration, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`. */
        #[IncludeDependent(RegistrationInclude::class)] public ?array $includable = null,
        /** @var list<RegistrationInclude> The includes asked for that are held back until the caller confirms it is them (API-25). Given only by a read that sent `include`. */
        #[IncludeDependent(RegistrationInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The same registration with what the reader of includes gave beside it.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => array_values(array_filter($included->includable, static fn (RecordIncludeName $name): bool => $name instanceof RegistrationInclude)),
            'includeWaiting' => array_values(array_filter($included->waiting, static fn (RecordIncludeName $name): bool => $name instanceof RegistrationInclude)),
        ]);
    }

    /**
     * The same registration with the levels it may change to, as its read alone gives them (EVT-44).
     *
     * @param  list<PricingLevelChangeOption>  $options  Each other level, with what a change to it costs or gives back.
     */
    public function withPricingLevelChanges(array $options): self
    {
        return clone ($this, ['pricingLevelChanges' => $options]);
    }

    /**
     * The registration a field shown with a permission is asked of.
     */
    #[\Override]
    public function shownFor(): ?RegistrationRecord
    {
        return $this->record;
    }

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }

    /**
     * The person it is billed to: whoever registered and paid it for someone else, as a person and not as
     * an admin; null where its person registered themselves, an admin or a key did, or the caller is not
     * told who registered it.
     */
    #[\Override]
    public function payerId(): ?PublicId
    {
        return $this->record?->registrarKey() === null ? null : $this->registeredBy?->id;
    }
}
