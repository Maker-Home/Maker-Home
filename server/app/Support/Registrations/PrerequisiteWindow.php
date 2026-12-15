<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Registrations\PrerequisiteCancelReason;
use App\Models\Sessions\Session;

/**
 * How a later registration whose prerequisite class was not passed stands (docs/design.md CERT-5): the
 * window to register for another session of the program that grants what it missed, which ends the setting
 * `prerequisiteRegisterWindowHours` after the earlier session's attendance was submitted, the classes open to
 * it now, and whether it is due to be canceled now, since when, and why. Worked out when asked and never
 * stored (P6).
 */
final readonly class PrerequisiteWindow
{
    /**
     * @param  PrerequisiteNotPassed  $notPassed  What was not passed.
     * @param  \DateTimeImmutable  $endsAt  When the window ends.
     * @param  list<Session>  $sessions  The classes open now that give what it missed in time, the first to start first: a session of the granting program, published, registered for here, open for registration, with a seat left, which ends no later than the later session starts.
     * @param  ?PrerequisiteCancelReason  $due  Why it is due to be canceled now; null while the window stands.
     * @param  \DateTimeImmutable  $dueSince  Since when it is due: the end of the window where that is why, and the moment the attendance was submitted otherwise; the end of the window while it stands.
     */
    public function __construct(
        public PrerequisiteNotPassed $notPassed,
        public \DateTimeImmutable $endsAt,
        public array $sessions,
        public ?PrerequisiteCancelReason $due,
        public \DateTimeImmutable $dueSince,
    ) {}
}
