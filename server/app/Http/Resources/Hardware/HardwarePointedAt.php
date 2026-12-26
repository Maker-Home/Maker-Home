<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * The session a piece of hardware reaches now (HW-11, HW-7): a check-in tablet pointed at a
 * session whose window has not closed, named by the session's id and its title. Worked out at each read, so a
 * tablet learns at its next call that it is idle once the session's window ends.
 *
 * The tablet's own read of itself also gives what its screen needs to check people in, and nothing more:
 * the session's start and end, and when check-in opens and closes. It is given them for its own class, a private one included, and every other read of the
 * hardware leaves them out.
 */
#[Example(['sessionId' => 'Fy7nG3wR', 'title' => 'CNC router basics', 'startsAt' => '2030-05-11T18:00:00Z', 'endsAt' => '2030-05-11T21:00:00Z'])]
final readonly class HardwarePointedAt
{
    /**
     * @param  PublicId  $sessionId  The session's id.
     * @param  string  $title  The session's title, which the tablet shows.
     * @param  ?\DateTimeInterface  $startsAt  The session's start. Given only to the tablet's own read of itself, and left out of every other read.
     * @param  ?\DateTimeInterface  $endsAt  The session's end. Given only to the tablet's own read of itself, and left out of every other read.
     * @param  ?HardwareCheckInWindow  $checkIn  When check-in at the session opens and closes. Given only to the tablet's own read of itself, and left out of every other read.
     */
    public function __construct(
        public PublicId $sessionId,
        public string $title,
        #[MayBeLeftOut] public ?\DateTimeInterface $startsAt = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $endsAt = null,
        #[MayBeLeftOut] public ?HardwareCheckInWindow $checkIn = null,
    ) {}
}
