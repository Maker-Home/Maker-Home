<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Enums\Sessions\Attendance;
use App\Enums\Sessions\RegistrationState;
use App\Http\Resources\Reference;
use App\Models\Sessions\Session;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One person on the roster of a session (ADM-1, EVT-9, EVT-10, EVT-12): the registration, the person, where
 * it stands and each document the session asks that they have still to sign, with who still signs it, how
 * many guests they bring, the address of the roster's photo of them where it is given, whether they attended
 * and their check-in, the record listSessionCheckIns lists, so the roster is read in one list (POR-12), when
 * the session pass that works was last issued (EVT-33), where they are marked no-shows, and their mark of
 * completion with what they earned, or of Did not complete with its note and the note of an earlier session
 * of the program they did not complete, which only a caller who reads the roster is given, and what it rests
 * on and what rests on it (CERT-5). An admin who reads the roster is given every person. An instructor of
 * the session is given every person, and only what taking attendance needs: when the registration was made,
 * and what it rests on and what rests on it, are left out. Who let the person in at the door with a walk-in
 * code (EVT-40) is read from the code the registration names, never stored twice, and given to a caller who
 * sees who is registered for the session. Where the link to sign would go, in part, is given to a caller
 * who reads the session's roster (AGR-6). Its money, what of a canceled registration is not refunded yet and
 * the payment it is owed on (EVT-8), is given only to a caller who may see the person's money. Whether the
 * person has completed the session's program (EVT-1) is given only to a caller who may view the holdings of
 * every certification the program grants, a holding limited to the program counting. How many messages
 * there are about each registration, how many of them are unread to the caller, and when the newest was
 * written, by whom and its first line (EVT-46), is given to a caller who may read them, an instructor named
 * on the session among them, and never to a check-in tablet's key.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'confirmed', 'createdAt' => '2030-01-15T14:05:00Z', 'guestCount' => 0, 'passIssuedAt' => null, 'photoUrl' => 'https://server.example.org/api/v1/registrations/Bs5kD8tL/photo?v=3f9a1c2b7d4e5f60', 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null, 'completionNote' => null, 'noShow' => false, 'emailHint' => null, 'guardianOnRecord' => false, 'programCompleted' => false, 'messageCount' => 2, 'lastMessageAt' => '2030-05-09T15:12:00Z', 'unreadMessageCount' => 1, 'lastMessageWrittenAs' => 'student', 'lastMessageExcerpt' => 'Do I need to bring my own safety glasses?'])]
final readonly class Registrant implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  Reference  $person  Who is registered.
     * @param  RegistrationState  $state  Where it stands.
     * @param  list<CheckInToSign>  $toSign  Each document the session asks to be signed that they are not current in now, with who still signs it, in order: where the session asks what its place requires, the agreements its area and each area above list, nearest first (held elsewhere, what the areas at the top list; online, none); then each a session's program asks; empty where nothing is left.
     * @param  ?\DateTimeInterface  $createdAt  When they were registered; left out for an instructor.
     * @param  int  $guestCount  How many guests they bring, each taking a seat and none named.
     * @param  ?\DateTimeInterface  $passIssuedAt  When the session pass that works was last issued, for a seat priced as a nonmember's; null where it has no working pass.
     * @param  ?string  $photoUrl  The address of the roster's photo of them: readRegistrationPhoto for the registration on this server, whose query changes when the photo does, so a changed photo is a new address. Given only for a registration confirmed, of a person with a private photo the caller is given or a photo they gave; null otherwise.
     * @param  ?Attendance  $attendance  Attended once checked in; a no-show once attendance is submitted, where not checked in and not canceled before the cancellation deadline; null otherwise.
     * @param  ?CheckIn  $checkIn  Their check-in at the session, as listSessionCheckIns answers it, with when they arrived and were checked in, how many guests came and what is left to sign; null before they arrive.
     * @param  ?\DateTimeInterface  $completedAt  When they were marked completed; null for not marked.
     * @param  ?\DateTimeInterface  $notCompletedAt  When they were marked Did not complete: they came and did not finish, and are granted nothing; null for not so marked.
     * @param  ?string  $completionNote  Why they did not complete it, and what is left to do, for whoever teaches them next; null for not so marked. Given to a caller who reads the session's roster.
     * @param  ?NotCompletedBefore  $notCompletedBefore  The latest earlier session of the same program they were marked Did not complete in, with its note; null for none. Given to a caller who reads the session's roster.
     * @param  list<Reference>  $earnedCertifications  The certifications they earned by completing it, by name; empty for none.
     * @param  bool  $noShow  Whether they are marked a no-show.
     * @param  ?list<RegistrationRestsOn>  $restsOn  For each certification its session requires that its person does not hold yet and has on its way, the earlier registration of theirs that gives it (CERT-5); empty where it rests on nothing; left out for an instructor.
     * @param  ?list<LinkedRegistration>  $linked  The registrations of the same person that a cancel of it cancels with it, the earliest session first: those that rest on it, down the chain, and each earlier one it rests on that nothing else of theirs would (CERT-5, EVT-7); empty where none is; left out for an instructor.
     * @param  ?Reference  $walkInBy  The instructor whose walk-in code the registration was made with (EVT-40); null for one made without a code.
     * @param  ?string  $emailHint  The address the person's own messages go to, in part, as `s•••@g•••.com`, where the link to sign goes (AGR-6); null where `toSign` is empty, or no address is on record.
     * @param  ?bool  $guardianOnRecord  Whether the person is under 18 with a parent or guardian on record who has an email address, whom the link to sign goes to as well (AGR-8); false where `toSign` is empty.
     * @param  ?RegistrantMoney  $money  What was paid for it and is not refunded yet, and the payment it is owed on (EVT-8); left out for a caller who may not see the person's money.
     * @param  ?bool  $programCompleted  Whether the person has completed the session's program: holds, counting now, every certification it grants, so nobody has completed one that grants none (EVT-1). Given to a caller who may view the holdings of every certification it grants, a holding limited to the program counting, and left out for anyone else and for a session of an event or of a program that grants nothing.
     * @param  ?Session  $record  The session, which the fields shown with a permission are asked of; never written in the answer.
     * @param  ?Reference  $pricingLevel  The pricing level they registered as, where the session offers several (EVT-43).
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
        public ?CheckIn $checkIn,
        public ?\DateTimeInterface $completedAt,
        public ?\DateTimeInterface $notCompletedAt,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView)] public ?string $completionNote,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView)] public ?NotCompletedBefore $notCompletedBefore,
        #[References('certification')] public array $earnedCertifications,
        public bool $noShow,
        #[MayBeLeftOut] #[Derived] public ?array $restsOn = null,
        #[MayBeLeftOut] #[Derived] public ?array $linked = null,
        #[ShownWith(Permission::EventsRegistrationView)] #[References('person')] public ?Reference $walkInBy = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView)] public ?string $emailHint = null,
        #[ShownWith(Permission::EventsRosterView, Permission::EventsRosterMineView)] public ?bool $guardianOnRecord = null,
        #[MayBeLeftOut] #[Derived] public ?RegistrantMoney $money = null,
        #[MayBeLeftOut] #[Derived] public ?bool $programCompleted = null,
        private ?Session $record = null,
        #[References('pricingLevel')] public ?Reference $pricingLevel = null,
        /** @var ?int How many messages there are about the registration, between its person's side and the session's instructors (EVT-46); null to a caller who may not read them, a check-in tablet's key among them. */
        #[ShownWith(Permission::EventsRegistrationMessageView, Permission::EventsRegistrationMessageMineView)] #[Derived] public ?int $messageCount = null,
        /** @var ?\DateTimeInterface When the newest message about it was written; null for none, and to a caller who may not read them. */
        #[ShownWith(Permission::EventsRegistrationMessageView, Permission::EventsRegistrationMessageMineView)] #[Derived] public ?\DateTimeInterface $lastMessageAt = null,
        /** @var ?int How many messages of the person's side are unread to the caller: written after the caller last opened the thread or replied in it, or all of them where the caller never has, never one the caller wrote (EVT-46); 0 to an integration key alone, and null to a caller who may not read them. */
        #[ShownWith(Permission::EventsRegistrationMessageView, Permission::EventsRegistrationMessageMineView)] #[Derived] public ?int $unreadMessageCount = null,
        /** @var ?RegistrationMessageWrittenAs What the writer of the newest message was to the registration; null for none, and to a caller who may not read them. */
        #[ShownWith(Permission::EventsRegistrationMessageView, Permission::EventsRegistrationMessageMineView)] #[Derived] public ?RegistrationMessageWrittenAs $lastMessageWrittenAs = null,
        /** @var ?string The first line of the newest message's words, 120 characters at most; null for none, and to a caller who may not read them. */
        #[ShownWith(Permission::EventsRegistrationMessageView, Permission::EventsRegistrationMessageMineView)] #[Derived] public ?string $lastMessageExcerpt = null,
    ) {}

    /**
     * The session, whose roster the fields shown with a permission are asked of.
     */
    #[\Override]
    public function shownFor(): ?Session
    {
        return $this->record;
    }
}
