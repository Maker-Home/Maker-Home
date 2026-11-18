<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Events\EventSeatsStanding;

/**
 * How an event's seats stand, as the server works it out (docs/design.md EVT-6): its limit, the seats left,
 * which are the limit less the seats taken and never below none, and how they stand. A limit counts the
 * people who attend, never an instructor.
 */
final readonly class CalendarSeats
{
    /**
     * @param  ?int  $limit  How many people may attend; null for no limit, or where nobody registers here.
     * @param  ?int  $left  The seats left; null where there is no limit.
     * @param  EventSeatsStanding  $standing  How they stand.
     * @param  bool  $waitlistOpen  Whether a person may join its waitlist: it has a limit, takes registrations, and has no seat for a caller not on the list.
     * @param  ?\DateTimeInterface  $reservedForWaitlistUntil  Until when the seats left are for the people on its waiting list alone, where everyone waiting is told of a seat that opens; null where anyone may take them.
     */
    public function __construct(
        public ?int $limit,
        public ?int $left,
        public EventSeatsStanding $standing,
        public bool $waitlistOpen = false,
        public ?\DateTimeInterface $reservedForWaitlistUntil = null,
    ) {}

    /**
     * The same seats, saying whether a person may join the waitlist, and until when the seats left are for
     * the people on it alone.
     *
     * @param  bool  $takesRegistrations  Whether the event takes registrations now.
     * @param  ?\DateTimeInterface  $reservedUntil  Until when the seats left are for the people waiting alone; null for none.
     */
    public function withWaitlist(bool $takesRegistrations, ?\DateTimeInterface $reservedUntil = null): self
    {
        return new self($this->limit, $this->left, $this->standing, $takesRegistrations && $this->limit !== null && $this->left === 0, $takesRegistrations ? $reservedUntil : null);
    }
}
