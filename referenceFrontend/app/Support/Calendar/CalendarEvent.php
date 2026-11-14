<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\Enums\CalendarSeats;
use App\Enums\CalendarShow;
use App\Enums\CalendarTone;

/**
 * One line of the calendar, as `<x-calendar.event>` draws it: everything a person needs to choose an
 * event, and the one link to it. Every word comes from what the API answers for the event; this holds
 * them and decides nothing. No operation answers events yet, so nothing but the component page makes one.
 */
final readonly class CalendarEvent
{
    /** @var list<string> What it asks of a person who has it, each as a small plain mark: an age line, members only. */
    public array $asks;

    /** @var list<string> What it asks that the person lacks, each as a small amber mark. */
    public array $lacks;

    /** @var list<CalendarShow> The chips it matches. */
    public array $matches;

    /**
     * @param  string  $href  The event's own page.
     * @param  string  $kind  Its kind in words: "Class", "Course · 4 Wednesdays", "Drop-in", or the
     *                        organization's own category.
     * @param  CalendarTone  $kindTone  The colour of the kind's mark.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When it starts, in the organization's time zone.
     * @param  \DateTimeImmutable  $ends  When it ends, in the organization's time zone.
     * @param  string  $place  Where it is.
     * @param  string  $seatsWords  How its seats stand in words: "5 seats left", "Full", "No sign-up needed".
     * @param  CalendarSeats  $seats  How its seats stand, for the mark beside the words.
     * @param  string  $price  The price the person pays, in words: "$40", "Free".
     * @param  ?string  $otherPrice  The other price, small under it, such as the member's; null for none.
     * @param  string  $action  What its one button says: "Register", "Join the waitlist", "Details".
     * @param  bool  $actionLeads  Whether the button is the page's main kind.
     * @param  bool  $mine  Whether the person is registered for it.
     * @param  list<string>  $asks  What it asks of a person who has it.
     * @param  list<string>  $lacks  What it asks that the person lacks.
     * @param  list<CalendarShow>  $matches  The chips it matches.
     */
    public function __construct(
        public string $href,
        public string $kind,
        public CalendarTone $kindTone,
        public string $title,
        public \DateTimeImmutable $starts,
        public \DateTimeImmutable $ends,
        public string $place,
        public string $seatsWords,
        public CalendarSeats $seats,
        public string $price,
        public ?string $otherPrice,
        public string $action,
        public bool $actionLeads,
        public bool $mine = false,
        array $asks = [],
        array $lacks = [],
        array $matches = [],
    ) {
        $this->asks = $asks;
        $this->lacks = $lacks;
        $this->matches = $matches;
    }

    /**
     * When it is, as the line says it: "6:30 pm to 9:00 pm".
     */
    public function when(): string
    {
        return $this->starts->format('g:i a').' to '.$this->ends->format('g:i a');
    }

    /**
     * The day it starts on, as `Y-m-d`, which the list groups by and the month marks.
     */
    public function day(): string
    {
        return $this->starts->format('Y-m-d');
    }
}
