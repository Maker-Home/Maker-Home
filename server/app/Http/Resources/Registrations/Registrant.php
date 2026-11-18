<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\EventGround\Attendance;
use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One person on the roster of an event (docs/design.md ADM-1, EVT-9, EVT-10, EVT-12): the registration, the
 * person, where it stands and whether they are current in the waiver the event asks, how many guests they
 * bring, whether the roster's photo of them is given, whether they attended and when they were last checked in, where they are marked no-shows, and their mark of completion with what they
 * earned, its ID check step where the class has one (CERT-15), and what it rests on and what rests on it (CERT-5). An admin is given only the people whose names they may see (R129). An instructor of the class is
 * given every person, and only what taking attendance needs: when the registration was made, and what it
 * rests on and what rests on it, are left out. Who let the person in at the door with an event walk-in
 * code (EVT-40) is read from the code the registration names, never stored twice, and given to a caller
 * who sees who is registered for every event.
 */
final readonly class Registrant
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  AttendeeSummary  $person  Who is registered.
     * @param  RegistrationState  $state  Where it stands.
     * @param  ?bool  $waiverCurrent  Whether they are current in the waiver now; null for an event that asks none.
     * @param  ?\DateTimeInterface  $createdAt  When they were registered; left out for an instructor.
     * @param  int  $guestCount  How many guests they bring, each taking a seat and none named.
     * @param  bool  $hasPhoto  Whether their photo is given, read by its own operation: only for a
     *                          registration confirmed, of a person with an orientation photo or one they gave.
     * @param  ?Attendance  $attendance  Attended once checked in at any meeting; a no-show once attendance is submitted, where checked in at none and not canceled before the cancellation deadline; null otherwise.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were last checked in at a meeting; null for never.
     * @param  ?\DateTimeInterface  $completedAt  When they were marked completed; null for not marked.
     * @param  list<CertificationSummary>  $earnedCertifications  The certifications they earned by completing it, by name; empty for none.
     * @param  list<PublicId>  $noShowMeetingIds  The meetings they are marked no-shows at; empty for none.
     * @param  ?RegistrantIdentityCheck  $identityCheck  Their ID check step; null where the class's course grants no certification that requires an ID check.
     * @param  ?list<RegistrationRestsOn>  $restsOn  For each certification its class requires that its person does not hold yet and has on its way, the earlier registration of theirs that gives it (CERT-5); empty where it rests on nothing; left out for an instructor.
     * @param  ?list<HeldUpRegistration>  $heldUp  The later registrations of the same person that rest on it, down the chain (CERT-5); empty where none does; left out for an instructor.
     * @param  ?PersonSummary  $walkInBy  The instructor whose event walk-in code the registration was made with (EVT-40); null for one made without a code.
     */
    public function __construct(
        public PublicId $id,
        public AttendeeSummary $person,
        public RegistrationState $state,
        public ?bool $waiverCurrent,
        #[MayBeLeftOut] public ?\DateTimeInterface $createdAt,
        public int $guestCount,
        public bool $hasPhoto,
        public ?Attendance $attendance,
        public ?\DateTimeInterface $checkedInAt,
        public ?\DateTimeInterface $completedAt,
        public array $earnedCertifications,
        public array $noShowMeetingIds,
        public ?RegistrantIdentityCheck $identityCheck,
        #[MayBeLeftOut] public ?array $restsOn = null,
        #[MayBeLeftOut] public ?array $heldUp = null,
        #[ShownWith(Permission::EventsRegistrationViewAll)] public ?PersonSummary $walkInBy = null,
    ) {}
}
