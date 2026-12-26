<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Registrations\Registration;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\NoShows\NoShow;
use App\Support\NoShows\NoShowAppealStanding;

/**
 * A registration that is a no-show, on the ladder of the no-show policy (EVT-21): whether
 * it counts and its step, both worked out when read and never stored, and when it was acknowledged and
 * excused, until when it may be appealed and the appeal on file (EVT-22). Whether it counts and its step
 * tell of the person's other missed sessions, so they are given to the person, a guardian reading for them,
 * and a caller who reads blocks from registering for that person, and left out for anyone else who reads
 * the registration, who still sees that it is a no-show. Until when it may be appealed, and the appeal,
 * are given to them and to the token of the link that appeals it, which reads no step.
 */
#[Example(['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appealUntil' => '2030-05-18T04:00:00Z'])]
final readonly class RegistrationNoShow implements ShownForRecord
{
    /**
     * @param  bool  $counts  Whether it counts: it is not excused, and its session has a seat limit or the policy counts one without.
     * @param  ?int  $step  Its step, 1 or more: one more than the person's other counted no-shows whose session ended in the policy's window before its own; step 1 is a warning, and a later step calls for a block that an admin decides. Null where it does not count.
     * @param  ?\DateTimeInterface  $acknowledgedAt  When its person, or their guardian, acknowledged it as a warning (acknowledgeNoShow); null for one not acknowledged.
     * @param  ?\DateTimeInterface  $excusedAt  When an admin excused it, so it counts for nothing; null for one not excused.
     * @param  ?\DateTimeInterface  $appealUntil  When appeals of it close (appealNoShow), the start of a day where the organization is, the moment itself counting as closed; null where it does not count.
     * @param  ?RegistrationNoShowAppeal  $appeal  Its appeal and where that stands; null where none was made.
     * @param  ?Registration  $record  The registration the permission of a field shown with one is asked of; null where the caller is to be given none of them.
     */
    public function __construct(
        #[ShownWith(Permission::EventsRegistrationBlockView, Permission::EventsRegistrationMineAcknowledgeNoShow)] #[Derived] public bool $counts,
        #[ShownWith(Permission::EventsRegistrationBlockView, Permission::EventsRegistrationMineAcknowledgeNoShow)] #[Derived] public ?int $step,
        public ?\DateTimeInterface $acknowledgedAt,
        public ?\DateTimeInterface $excusedAt,
        #[ShownWith(Permission::EventsRegistrationBlockView, Permission::EventsRegistrationMineAcknowledgeNoShow, Permission::EventsNoShowAppealMineCreate)] #[Derived] public ?\DateTimeInterface $appealUntil = null,
        #[ShownWith(Permission::EventsRegistrationBlockView, Permission::EventsRegistrationMineAcknowledgeNoShow, Permission::EventsNoShowAppealMineCreate)] #[Derived] public ?RegistrationNoShowAppeal $appeal = null,
        private ?Registration $record = null,
    ) {}

    /**
     * A no-show's place on the ladder as the API gives it; not counted where the ladder has none for it.
     *
     * @param  Registration  $registration  The registration, a no-show.
     * @param  ?NoShow  $noShow  Its place on the ladder; null for none.
     * @param  ?NoShowAppealStanding  $appeal  Where it stands for an appeal; null where that is not read.
     */
    public static function of(Registration $registration, ?NoShow $noShow, ?NoShowAppealStanding $appeal): self
    {
        $counts = $noShow !== null && $noShow->counts;
        $made = $appeal?->appeal;
        $status = $appeal?->status;

        return new self(
            $counts,
            $noShow?->step,
            $registration->no_show_acknowledged_at,
            $registration->no_show_excused_at,
            $counts ? $appeal?->closesAt : null,
            $made === null || $status === null ? null : new RegistrationNoShowAppeal($made->publicId(), $status),
            $registration,
        );
    }

    /**
     * The registration whether it counts and its step are asked of.
     */
    #[\Override]
    public function shownFor(): ?Registration
    {
        return $this->record;
    }
}
