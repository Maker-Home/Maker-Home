<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Sessions\SessionSeatsState;
use App\Support\Contract\Example;

/**
 * How a session's seats stand, as the server works it out (EVT-6): its limit, the seats left,
 * which are the limit less the seats taken and never below none, and how they stand. A limit counts the
 * people who attend, never an instructor.
 */
#[Example(['limit' => 8, 'left' => 2, 'state' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null])]
final readonly class SessionSeats
{
    /**
     * @param  ?int  $limit  How many people may attend; null for no limit, or where nobody registers here.
     * @param  ?int  $left  The seats left; null where there is no limit.
     * @param  SessionSeatsState  $state  How they stand.
     * @param  bool  $waitlistOpen  Whether a person may join its waitlist: it has a limit, takes registrations, and has no seat for a caller not on the list.
     * @param  ?\DateTimeInterface  $reservedForWaitlistUntil  Until when the seats left are for the people on its waiting list alone, where everyone waiting is told of a seat that opens; null where anyone may take them.
     */
    public function __construct(
        public ?int $limit,
        public ?int $left,
        public SessionSeatsState $state,
        public bool $waitlistOpen = false,
        public ?\DateTimeInterface $reservedForWaitlistUntil = null,
    ) {}

    /**
     * The same seats, saying whether a person may join the waitlist, and until when the seats left are for
     * the people on it alone.
     *
     * @param  bool  $takesRegistrations  Whether the session takes registrations now.
     * @param  ?\DateTimeInterface  $reservedUntil  Until when the seats left are for the people waiting alone; null for none.
     */
    public function withWaitlist(bool $takesRegistrations, ?\DateTimeInterface $reservedUntil = null): self
    {
        return new self($this->limit, $this->left, $this->state, $takesRegistrations && $this->limit !== null && $this->left === 0, $takesRegistrations ? $reservedUntil : null);
    }
}
