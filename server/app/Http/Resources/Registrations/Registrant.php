<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\Permission;
use App\Enums\EventGround\Attendance;
use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Events\Event;
use App\Support\Contract\Derived;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One person on the roster of an event (docs/design.md ADM-1, EVT-9, EVT-10, EVT-12): the registration, the
 * person, where it stands and each document the event asks that they have still to sign, with who still signs it, how many guests they
 * bring, whether the roster's photo of them is given, whether they attended and when they were last
 * checked in, when the class pass that works was last issued (EVT-33), where they are marked no-shows, and their mark of completion with what they earned, and
 * what it rests on and what rests on it (CERT-5). An admin is given only the people whose names they may
 * see (R129). An instructor of the class is
 * given every person, and only what taking attendance needs: when the registration was made, and what it
 * rests on and what rests on it, are left out. Who let the person in at the door with an event walk-in
 * code (EVT-40) is read from the code the registration names, never stored twice, and given to a caller
 * who sees who is registered for the event. Where the link to sign would go, in part, is given
 * to a caller who reads the event's roster (AGR-6). Its money, what of a canceled registration is not
 * refunded yet and the payment it is owed on (EVT-8), is given only to a caller who may see the person's money.
 * Whether the person has completed the class's course (EVT-1) is given only to a caller who may view the
 * holdings of every certification the course grants, a holding limited to the course counting.
 */
final readonly class Registrant implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  AttendeeSummary  $person  Who is registered.
     * @param  RegistrationState  $state  Where it stands.
     * @param  ?bool  $waiverCurrent  Whether nothing is left for them to sign: `toSign` is empty. Null for an event that asks nothing to be signed. It goes once the screens read `toSign`.
     * @param  ?list<AgreementSigner>  $waiverStillToSign  Who still signs the first document of `toSign`: `person`, the person themselves, and for a person under 18 `guardian`, a parent or guardian, each until their part counts. Empty where nothing is left; null for an event that asks nothing to be signed. It goes once the screens read `toSign`.
     * @param  ?list<AgreementSigner>  $waiverSigners  The parts the first document of `toSign` takes for the person now: `person` alone for an adult, and `person` then `guardian` for a person under 18; `waiverStillToSign` is always among them. Where nothing is left, the parts a document takes for them. Null for an event that asks nothing to be signed. It goes once the screens read `toSign`.
     * @param  list<CheckInToSign>  $toSign  Each document the event asks to be signed that they are not current in now, with who still signs it, in order: where the event asks what its place requires, the agreements its area and each area above list, nearest first (held elsewhere, what the areas at the top list; online, none); then each a class's course asks; empty where nothing is left.
     * @param  ?\DateTimeInterface  $createdAt  When they were registered; left out for an instructor.
     * @param  int  $guestCount  How many guests they bring, each taking a seat and none named.
     * @param  ?\DateTimeInterface  $passIssuedAt  When the class pass that works was last issued, for a seat priced as a nonmember's; null where it has no working pass.
     * @param  bool  $hasPhoto  Whether their photo is given, read by its own operation: only for a
     *                          registration confirmed, of a person with a private photo or one they gave.
     * @param  ?Attendance  $attendance  Attended once checked in at any meeting; a no-show once attendance is submitted, where checked in at none and not canceled before the cancellation deadline; null otherwise.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were last checked in at a meeting; null for never.
     * @param  ?\DateTimeInterface  $completedAt  When they were marked completed; null for not marked.
     * @param  list<CertificationSummary>  $earnedCertifications  The certifications they earned by completing it, by name; empty for none.
     * @param  list<PublicId>  $noShowMeetingIds  The meetings they are marked no-shows at; empty for none.
     * @param  ?list<RegistrationRestsOn>  $restsOn  For each certification its class requires that its person does not hold yet and has on its way, the earlier registration of theirs that gives it (CERT-5); empty where it rests on nothing; left out for an instructor.
     * @param  ?list<HeldUpRegistration>  $heldUp  The later registrations of the same person that rest on it, down the chain (CERT-5); empty where none does; left out for an instructor.
     * @param  ?PersonSummary  $walkInBy  The instructor whose event walk-in code the registration was made with (EVT-40); null for one made without a code.
     * @param  ?string  $waiverAddressHint  Deprecated: the same as emailHint, which replaces it. It goes.
     * @param  ?bool  $waiverGuardianOnRecord  Deprecated: the same as guardianOnRecord, which replaces it. It goes.
     * @param  ?string  $emailHint  The address the person's own messages go to, in part, as `s•••@g•••.com`, where the link to sign goes (AGR-6); null where `toSign` is empty, or no address is on record.
     * @param  ?bool  $guardianOnRecord  Whether the person is under 18 with a parent or guardian on record who has an email address, whom the link to sign goes to as well (AGR-8); false where `toSign` is empty.
     * @param  ?RegistrantMoney  $money  What was paid for it and is not refunded yet, and the payment it is owed on (EVT-8); left out for a caller who may not see the person's money.
     * @param  ?bool  $courseCompleted  Whether the person has completed the class's course: holds, counting now, every certification it grants, so nobody has completed one that grants none (EVT-1). Given to a caller who may view the holdings of every certification it grants, a holding limited to the course counting, and left out for anyone else and for an event of no course or of one that grants nothing.
     * @param  ?Event  $record  The event, which the fields shown with a permission are asked of; never written in the answer.
     */
    public function __construct(
        public PublicId $id,
        public AttendeeSummary $person,
        public RegistrationState $state,
        #[Derived] public ?bool $waiverCurrent,
        #[Derived] public ?array $waiverStillToSign,
        #[Derived] public ?array $waiverSigners,
        #[Derived] public array $toSign,
        #[MayBeLeftOut] public ?\DateTimeInterface $createdAt,
        public int $guestCount,
        public ?\DateTimeInterface $passIssuedAt,
        public bool $hasPhoto,
        public ?Attendance $attendance,
        public ?\DateTimeInterface $checkedInAt,
        public ?\DateTimeInterface $completedAt,
        public array $earnedCertifications,
        public array $noShowMeetingIds,
        #[MayBeLeftOut] #[Derived] public ?array $restsOn = null,
        #[MayBeLeftOut] #[Derived] public ?array $heldUp = null,
        #[ShownWith(Permission::EventsRegistrationViewAll)] public ?PersonSummary $walkInBy = null,
        #[ShownWith(Permission::EventsRosterView)] public ?string $waiverAddressHint = null,
        #[ShownWith(Permission::EventsRosterView)] public ?bool $waiverGuardianOnRecord = null,
        #[ShownWith(Permission::EventsRosterView)] public ?string $emailHint = null,
        #[ShownWith(Permission::EventsRosterView)] public ?bool $guardianOnRecord = null,
        #[MayBeLeftOut] #[Derived] public ?RegistrantMoney $money = null,
        #[MayBeLeftOut] #[Derived] public ?bool $courseCompleted = null,
        private ?Event $record = null,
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
