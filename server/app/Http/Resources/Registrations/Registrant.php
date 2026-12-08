<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Enums\EventGround\Attendance;
use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Reference;
use App\Models\Events\Event;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One person on the roster of an event (docs/design.md ADM-1, EVT-9, EVT-10, EVT-12): the registration, the
 * person, where it stands and each document the event asks that they have still to sign, with who still signs it, how many guests they
 * bring, the address of the roster's photo of them where it is given, whether they attended and when they were last
 * checked in, when the class pass that works was last issued (EVT-33), where they are marked no-shows, and their mark of completion with what they earned, or of Did not complete
 * with its note and the note of an earlier class of the course they did not complete, which only a caller who
 * reads the roster is given, and
 * what it rests on and what rests on it (CERT-5). An admin who reads the roster is given every
 * person. An instructor of the class is
 * given every person, and only what taking attendance needs: when the registration was made, and what it
 * rests on and what rests on it, are left out. Who let the person in at the door with an event walk-in
 * code (EVT-40) is read from the code the registration names, never stored twice, and given to a caller
 * who sees who is registered for the event. Where the link to sign would go, in part, is given
 * to a caller who reads the event's roster (AGR-6). Its money, what of a canceled registration is not
 * refunded yet and the payment it is owed on (EVT-8), is given only to a caller who may see the person's money.
 * Whether the person has completed the class's course (EVT-1) is given only to a caller who may view the
 * holdings of every certification the course grants, a holding limited to the course counting. How many
 * messages there are about each registration, and when the newest was written (EVT-46), is given to a caller
 * who may read them, an instructor named on the class among them, and never to a check-in tablet's key.
 */
final readonly class Registrant implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  Reference  $person  Who is registered.
     * @param  RegistrationState  $state  Where it stands.
     * @param  list<CheckInToSign>  $toSign  Each document the event asks to be signed that they are not current in now, with who still signs it, in order: where the event asks what its place requires, the agreements its area and each area above list, nearest first (held elsewhere, what the areas at the top list; online, none); then each a class's course asks; empty where nothing is left.
     * @param  ?\DateTimeInterface  $createdAt  When they were registered; left out for an instructor.
     * @param  int  $guestCount  How many guests they bring, each taking a seat and none named.
     * @param  ?\DateTimeInterface  $passIssuedAt  When the class pass that works was last issued, for a seat priced as a nonmember's; null where it has no working pass.
     * @param  ?string  $photoUrl  The address of the roster's photo of them: readEventRegistrationPhoto for the registration on this server, whose query changes when the photo does, so a changed photo is a new address. Given only for a registration confirmed, of a person with a private photo the caller is given or a photo they gave; null otherwise.
     * @param  ?Attendance  $attendance  Attended once checked in at any meeting; a no-show once attendance is submitted, where checked in at none and not canceled before the cancellation deadline; null otherwise.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were last checked in at a meeting; null for never.
     * @param  ?\DateTimeInterface  $completedAt  When they were marked completed; null for not marked.
     * @param  ?\DateTimeInterface  $notCompletedAt  When they were marked Did not complete: they came and did not finish, and are granted nothing; null for not so marked.
     * @param  ?string  $completionNote  Why they did not complete it, and what is left to do, for whoever teaches them next; null for not so marked. Given to a caller who reads the event's roster.
     * @param  ?NotCompletedBefore  $notCompletedBefore  The latest earlier class of the same course they were marked Did not complete in, with its note; null for none. Given to a caller who reads the event's roster.
     * @param  list<Reference>  $earnedCertifications  The certifications they earned by completing it, by name; empty for none.
     * @param  list<PublicId>  $noShowMeetingIds  The meetings they are marked no-shows at; empty for none.
     * @param  ?list<RegistrationRestsOn>  $restsOn  For each certification its class requires that its person does not hold yet and has on its way, the earlier registration of theirs that gives it (CERT-5); empty where it rests on nothing; left out for an instructor.
     * @param  ?list<LinkedRegistration>  $linked  The registrations of the same person that a cancel of it cancels with it, each class's first meeting first: those that rest on it, down the chain, and each earlier one it rests on that nothing else of theirs would (CERT-5, EVT-7); empty where none is; left out for an instructor.
     * @param  ?Reference  $walkInBy  The instructor whose event walk-in code the registration was made with (EVT-40); null for one made without a code.
     * @param  ?string  $emailHint  The address the person's own messages go to, in part, as `s•••@g•••.com`, where the link to sign goes (AGR-6); null where `toSign` is empty, or no address is on record.
     * @param  ?bool  $guardianOnRecord  Whether the person is under 18 with a parent or guardian on record who has an email address, whom the link to sign goes to as well (AGR-8); false where `toSign` is empty.
     * @param  ?RegistrantMoney  $money  What was paid for it and is not refunded yet, and the payment it is owed on (EVT-8); left out for a caller who may not see the person's money.
     * @param  ?bool  $courseCompleted  Whether the person has completed the class's course: holds, counting now, every certification it grants, so nobody has completed one that grants none (EVT-1). Given to a caller who may view the holdings of every certification it grants, a holding limited to the course counting, and left out for anyone else and for an event of no course or of one that grants nothing.
     * @param  ?Event  $record  The event, which the fields shown with a permission are asked of; never written in the answer.
     * @param  ?Reference  $pricingLevel  The pricing level they registered as, which the roster shows, with a count of each level, where the event offers several (EVT-43).
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $person,
        public RegistrationState $state,
        #[Derived] public array $toSign,
        #[MayBeLeftOut] public ?\DateTimeInterface $createdAt,
        public int $guestCount,
        #[Derived] public ?\DateTimeInterface $passIssuedAt,
        #[Format(StringFormat::Uri)] public ?string $photoUrl,
        public ?Attendance $attendance,
        public ?\DateTimeInterface $checkedInAt,
        public ?\DateTimeInterface $completedAt,
        public ?\DateTimeInterface $notCompletedAt,
        #[ShownWith(Permission::EventsEventRosterView, Permission::EventsEventRosterMineView)] public ?string $completionNote,
        #[ShownWith(Permission::EventsEventRosterView, Permission::EventsEventRosterMineView)] public ?NotCompletedBefore $notCompletedBefore,
        #[References('certification')] public array $earnedCertifications,
        public array $noShowMeetingIds,
        #[MayBeLeftOut] #[Derived] public ?array $restsOn = null,
        #[MayBeLeftOut] #[Derived] public ?array $linked = null,
        #[ShownWith(Permission::EventsEventRegistrationView)] #[References('person')] public ?Reference $walkInBy = null,
        #[ShownWith(Permission::EventsEventRosterView, Permission::EventsEventRosterMineView)] public ?string $emailHint = null,
        #[ShownWith(Permission::EventsEventRosterView, Permission::EventsEventRosterMineView)] public ?bool $guardianOnRecord = null,
        #[MayBeLeftOut] #[Derived] public ?RegistrantMoney $money = null,
        #[MayBeLeftOut] #[Derived] public ?bool $courseCompleted = null,
        private ?Event $record = null,
        #[References('pricingLevel')] public ?Reference $pricingLevel = null,
        /** @var ?int How many messages there are about the registration, between its person's side and the class's instructors (EVT-46); null to a caller who may not read them, a check-in tablet's key among them. */
        #[ShownWith(Permission::EventsEventRegistrationMessageView, Permission::EventsEventRegistrationMessageMineView)] #[Derived] public ?int $messageCount = null,
        /** @var ?\DateTimeInterface When the newest message about it was written; null for none, and to a caller who may not read them. */
        #[ShownWith(Permission::EventsEventRegistrationMessageView, Permission::EventsEventRegistrationMessageMineView)] #[Derived] public ?\DateTimeInterface $lastMessageAt = null,
    ) {}

    /**
     * The event, whose roster the fields shown with a permission are asked of.
     */
    #[\Override]
    public function shownFor(): ?Event
    {
        return $this->record;
    }
}
