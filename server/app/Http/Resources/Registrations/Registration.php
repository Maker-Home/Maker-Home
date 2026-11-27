<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\BilledRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\EventGround\Attendance;
use App\Enums\EventGround\RegistrationState;
use App\Enums\Events\EventPriceFor;
use App\Http\Resources\Calendar\CalendarToSign;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Events\EventLink;
use App\Http\Resources\Events\PricingLevelSummary;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A registration for an event, as the API gives it (docs/design.md EVT-3, EVT-7, POR-8): the event and when
 * it starts, the person and who registered them, a person or an integration key, where it stands, whether it may be canceled now and until when, until when a cancel gives back everything, the price the seat was given and whether as a member's
 * or a nonmember's, the invoice it is on, its moments, whether the person attended and completed it, what it rests on and what rests on it (CERT-5), and, for a no-show, where it stands on the no-show policy's ladder and why an admin excused it (EVT-21). It is its person's record, given only to a
 * caller who may see that person's name (SEC-10); the price and the invoice only to one who may see their
 * money, as is what is owed back of one canceled with its event and not refunded yet, who registered them only to one who may see that person, and the integration key that registered
 * them only to one who may see integration keys. Where a person registered and paid it for someone else, it
 * is billed to them, so they are given it as their own, whether or not they are related to its person now
 * (PRM-15, EVT-3), and nothing else of that person.
 */
final readonly class Registration implements BilledRecordAnswer, ShownForRecord
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  PublicId  $eventId  The event.
     * @param  string  $eventTitle  The event's title.
     * @param  ?\DateTimeInterface  $eventStartsAt  When its event's first meeting starts, the moment until which it may be canceled; null for an event with no meeting yet.
     * @param  ?PersonSummary  $person  Who is registered. Null to the link that manages it while the address its confirmation went to is not proven, so a mistyped address learns no name.
     * @param  ?PersonSummary  $registeredBy  Who registered them: the person, their guardian or an admin; null where an integration key did.
     * @param  ?PublicId  $registeredByIntegrationKeyId  The integration key that registered them, where a key did; null where a person did. Given only to a caller who may see integration keys.
     * @param  RegistrationState  $state  Where it stands: awaiting payment, confirmed or canceled.
     * @param  EventPriceFor  $priceFor  Whether the seat was priced as a member's or a nonmember's.
     * @param  ?Money  $price  The seat's price they were given, before any discount and tax; nothing for one given at no charge.
     * @param  ?PublicId  $invoiceId  The invoice the seat is on; null for one with nothing to pay.
     * @param  bool  $withoutCharge  Whether an admin gave it at no charge.
     * @param  ?string  $reason  Why an admin registered the person, in the admin's words; null for one a person made.
     * @param  \DateTimeInterface  $createdAt  When it was made, which took its seat.
     * @param  ?\DateTimeInterface  $confirmedAt  When nothing was left to pay for it; null while something is.
     * @param  ?\DateTimeInterface  $canceledAt  When it was canceled, which freed its seat; null while it stands.
     * @param  ?string  $cancelReason  Why it was canceled, in plain words; null while it stands.
     * @param  bool  $mayCancel  Whether its person, their guardian or its link may cancel it now: it is not
     *                           canceled and its first meeting has not started.
     * @param  ?\DateTimeInterface  $mayCancelUntil  When its first meeting starts, after which only an admin cancels it; null for an event with no meeting yet.
     * @param  ?\DateTimeInterface  $fullRefundUntil  Until when a cancel of it gives back everything: its event's deadline, or the start where the event moved after its seat was taken (EVT-8); null for one canceled, or an event with no meeting yet.
     * @param  int  $guestCount  How many guests the person brings, each taking a seat and none named.
     * @param  ?\DateTimeInterface  $passIssuedAt  When the class pass that works was last issued, for a seat priced as a nonmember's; null where it has no working pass.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were last checked in at a meeting; null for never.
     * @param  ?Attendance  $attendance  Attended once checked in at any meeting; a no-show once attendance is submitted, where checked in at none and not canceled before the cancellation deadline; null otherwise.
     * @param  ?\DateTimeInterface  $completedAt  When they were marked completed, once the class's attendance is submitted; null before that, and for one not marked.
     * @param  list<RegistrationRestsOn>  $restsOn  For each certification its class requires that its person does not hold yet and has on its way, the earlier registration that gives it (CERT-5); empty where it rests on nothing.
     * @param  list<HeldUpRegistration>  $heldUp  The later registrations of the same person that rest on it, and that a person's cancel of it cancels too, down the chain (CERT-5, EVT-7); empty where none does, and for a caller who reaches it only as the person who registered it.
     * @param  ?RegistrationNoShow  $noShow  Where it stands on the no-show policy's ladder (EVT-21): whether it counts, its step, and when it was acknowledged and excused. Null unless attendance is noShow.
     * @param  ?NoShowExcuse  $noShowExcuse  Why an admin excused it as a no-show, and who did; null where it is not excused. Given to its person, a guardian reading for them, and a caller who reads blocks from registering for that person.
     * @param  ?Money  $refundOwed  For one canceled with its event, or after it, what was paid for it and is not refunded yet: the treasurer refunds it (EVT-8). Null where nothing is owed back, a refund under way included. Given only to a caller who may see the person's money.
     * @param  PublicId  $personId  Who is registered, whose record it is, whether named or not.
     * @param  ?RegistrationRecord  $record  The registration the permission of a field shown with one is asked of; null where the caller is to be given none of them.
     * @param  ?CourseSummary  $course  The course its class teaches, by its id and name: given by the list of a person's registrations, as the portal reads it, beside the course's documents and under the same rule; null for a general event and in every other answer (CNT-7).
     * @param  ?list<DocumentSummary>  $documents  The documents its class's course carries, such as a handout, that the caller may read, in the course's order: given by the list of a person's registrations, as the portal reads it, for a class, and empty where there are none; null for a general event and in every other answer (CNT-7).
     * @param  ?list<CalendarToSign>  $toSign  What its event asks its person to sign that they are not current in now, worked out at the moment of the answer: the agreements its place requires where it asks them, then each agreement its course asks, each by its document, its current version and that version's title, as the event's own `yours.toSign` gives them to the person. For a person under 18 a document is named while either their own part or a guardian's is missing. Given by the list of a person's registrations, and only to a caller who may read that person's agreements, as the read of them decides it: the person, their guardian, and a role that reads agreements; for one not canceled whose event has not ended, and empty for any other there and where nothing is left. Null to any other caller, and in every other answer (AGR-5, CNT-7).
     * @param  ?list<EventLink>  $links  The links its event lists of its own, such as an instructor's slides or a video, in order: given by the list of a person's registrations, as the portal reads it, to a caller given the event's links, as the event's own answer gives them, and empty where there are none; null to any other caller, a person whose registration for it is canceled among them, and in every other answer (EVT-11).
     * @param  ?PricingLevelSummary  $pricingLevel  The pricing level it holds: the one it was registered as, which it keeps whatever later becomes of the level, until it is changed (EVT-43, EVT-44): given in every answer; a page names it where the event offers several.
     * @param  bool  $mayChangePricingLevel  Whether the caller may change its pricing level now, by the one rule the change asks (EVT-44): its person, their guardian or whoever registered and paid for it until the time its event sets, where the event offers several levels and sets one; an admin who manages events, and an instructor of the class, until attendance is submitted. A list of a person's registrations answers it as the person would be answered.
     * @param  ?\DateTimeInterface  $pricingLevelChangeUntil  The moment after which its person changes its pricing level no more: the event's number of hours before its first meeting; null where no person may, or the event has no meeting yet.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $eventId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $eventTitle,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $eventStartsAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?PersonSummary $person,
        #[Visibility(VisibilityClass::Name)] public ?PersonSummary $registeredBy,
        #[Visibility(VisibilityClass::Name)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $registeredByIntegrationKeyId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public RegistrationState $state,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public EventPriceFor $priceFor,
        #[Visibility(VisibilityClass::Money)] public ?Money $price,
        #[Visibility(VisibilityClass::Money)] public ?PublicId $invoiceId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public bool $withoutCharge,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?string $reason,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $confirmedAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $canceledAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?string $cancelReason,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public bool $mayCancel,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $mayCancelUntil,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $fullRefundUntil,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public int $guestCount,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $passIssuedAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $checkedInAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?Attendance $attendance,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $completedAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public array $restsOn,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public array $heldUp,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?RegistrationNoShow $noShow,
        #[Visibility(VisibilityClass::Name)] #[ShownWith(Permission::EventsRegistrationBlockView, Permission::EventsEventRegistrationMineAcknowledgeNoShow)] public ?NoShowExcuse $noShowExcuse,
        #[Visibility(VisibilityClass::Money)] #[Derived] public ?Money $refundOwed,
        private PublicId $personId,
        private ?RegistrationRecord $record = null,
        #[Visibility(VisibilityClass::Name)] public ?CourseSummary $course = null,
        #[Visibility(VisibilityClass::Name)] public ?array $documents = null,
        #[Visibility(VisibilityClass::Name)] #[Derived] public ?array $toSign = null,
        #[Visibility(VisibilityClass::Name)] public ?array $links = null,
        #[Visibility(VisibilityClass::Name)] public ?PricingLevelSummary $pricingLevel = null,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public bool $mayChangePricingLevel = false,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $pricingLevelChangeUntil = null,
        /** @var ?list<PricingLevelChangeOption> Each other level its event offers, with what a change to it costs or gives back now and whether it is sold out, in the event's order: given by the read alone, where the caller may change it now, and null otherwise. */
        #[Visibility(VisibilityClass::Name)] #[ReadAlone] #[Derived] public ?array $pricingLevelChanges = null,
        /** @var ?list<string> The ids of the Store items its event lists, in the order they are shown, those the Store does not show among them: its course's for a class (EVT-45). Given by the list of a person's registrations, as the portal reads it, and empty where there are none; null in every other answer. listItems kept to the event answers them. */
        #[Visibility(VisibilityClass::Name)] public ?array $itemIds = null,
        /** @var ?\DateTimeInterface The moment from which a cancel of it gives back nothing of its materials fee, and the seat by the event's terms (EVT-7): the time for changing the pricing level, where its course or general event keeps the fee. Null where a cancel at any moment gives the fee back as the seat: the event keeps no fee, it has no meeting yet, the organization moved it after the seat was taken or canceled it, its level has no materials fee, or it was given at no charge. A canceled one keeps it, so the answer of its cancel says whether the fee was kept. */
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $materialsFeeKeptFrom = null,
    ) {}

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
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }

    /**
     * The person it is billed to: whoever registered and paid it for someone else, as a person and not as
     * an admin; null where its person registered themselves, an admin or a key did, or the caller is not
     * told who registered it.
     */
    #[\Override]
    public function billedTo(): ?PublicId
    {
        return $this->record?->registrarKey() === null ? null : $this->registeredBy?->id;
    }
}
