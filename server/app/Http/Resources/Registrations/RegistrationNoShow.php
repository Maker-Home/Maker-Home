<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Models\Registrations\Registration;
use App\Support\NoShows\NoShow;

/**
 * A registration that is a no-show, on the ladder of the no-show policy (docs/design.md EVT-21): whether
 * it counts and its step, both worked out when read and never stored, and when it was acknowledged and
 * excused.
 */
final readonly class RegistrationNoShow
{
    /**
     * @param  bool  $counts  Whether it counts: it is not excused, and its event has a seat limit or the policy counts one without.
     * @param  ?int  $step  Its step, 1 or more: one more than the person's other counted no-shows whose class ended in the policy's window before its own; step 1 is a warning, and a later step calls for a block that an admin decides. Null where it does not count.
     * @param  ?\DateTimeInterface  $acknowledgedAt  When its person, or their guardian, acknowledged it as a warning (acknowledgeNoShow); null for one not acknowledged.
     * @param  ?\DateTimeInterface  $excusedAt  When an admin excused it, so it counts for nothing; null for one not excused.
     */
    public function __construct(
        public bool $counts,
        public ?int $step,
        public ?\DateTimeInterface $acknowledgedAt,
        public ?\DateTimeInterface $excusedAt,
    ) {}

    /**
     * A no-show's place on the ladder as the API gives it; not counted where the ladder has none for it,
     * as while the migration of the no-shows' records is pending.
     *
     * @param  Registration  $registration  The registration, a no-show.
     * @param  ?NoShow  $noShow  Its place on the ladder; null for none.
     */
    public static function of(Registration $registration, ?NoShow $noShow): self
    {
        return new self($noShow !== null && $noShow->counts, $noShow?->step, $registration->no_show_acknowledged_at, $registration->no_show_excused_at);
    }
}
