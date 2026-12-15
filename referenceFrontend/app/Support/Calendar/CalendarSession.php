<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\ApiClient\ProgramPicture;
use App\Enums\CalendarSeats;
use App\Enums\CalendarTone;

/**
 * One line of the calendar, as `<x-calendar.session>` draws it: everything a person needs to choose an
 * session, and the one link to it. Every word comes from what the API answers for the session
 * ({@see CalendarLines}); this holds them and decides nothing.
 */
final readonly class CalendarSession
{
    /** @var list<string> Its age marks, each in the server's words, as a small plain mark; what it asks to be signed and the rest are said on its page. */
    public array $asks;

    /** @var list<string> What it asks that the person lacks, each as a small amber mark. */
    public array $lacks;

    /** @var list<CalendarMark> The marks after the first: two more categories at most, then a move or a canceling. */
    public array $marks;

    /**
     * @param  string  $href  The session's own page.
     * @param  string  $type  The first mark: "Drop-in", the organization's own category, or "Class".
     * @param  CalendarTone  $typeTone  The colour of the first mark.
     * @param  string  $title  Its title.
     * @param  \DateTimeImmutable  $starts  When it starts, in the organization's time zone.
     * @param  \DateTimeImmutable  $ends  When it ends, in the organization's time zone.
     * @param  string  $place  Where it is: an area's name, "Online", or the words of a place elsewhere;
     *                         empty where the server names none.
     * @param  ?string  $seatsWords  How its seats stand in words: "5 seats left", "Full", "No sign-up
     *                               needed"; null where there is nothing to say, as for no limit.
     * @param  CalendarSeats  $seats  How its seats stand, for the dot beside the words.
     * @param  ?string  $price  The price the person pays, in words: "$40", "Free"; null where the
     *                          server states none here.
     * @param  ?string  $otherPrice  The line small under it: the member's price for a visitor, "member
     *                               price" for a member; null for none.
     * @param  string  $action  What its one button says: "Register" where the server says the caller
     *                          may register, "Details" otherwise.
     * @param  bool  $actionLeads  Whether the button is the page's main type.
     * @param  bool  $mine  Whether the person is registered for it.
     * @param  list<string>  $asks  What it asks of a person who comes.
     * @param  list<string>  $lacks  What it asks that the person lacks.
     * @param  list<CalendarMark>  $marks  The marks after the first.
     * @param  ?ProgramPicture  $picture  Its picture, as the API gives it, which the list draws small beside the line; null for none.
     * @param  bool  $publicPicture  Whether the picture is drawn at its public address, for a visitor; false for a person signed in.
     */
    public function __construct(
        public string $href,
        public string $type,
        public CalendarTone $typeTone,
        public string $title,
        public \DateTimeImmutable $starts,
        public \DateTimeImmutable $ends,
        public string $place,
        public ?string $seatsWords,
        public CalendarSeats $seats,
        public ?string $price,
        public ?string $otherPrice,
        public string $action,
        public bool $actionLeads,
        public bool $mine = false,
        array $asks = [],
        array $lacks = [],
        array $marks = [],
        public ?ProgramPicture $picture = null,
        public bool $publicPicture = false,
    ) {
        $this->asks = $asks;
        $this->lacks = $lacks;
        $this->marks = $marks;
    }

    /**
     * When it is, as the line says it: "6:30 pm to 9:00 pm".
     */
    public function when(): string
    {
        return $this->starts->format('g:i a').' to '.$this->ends->format('g:i a');
    }

    /**
     * When and where, as the line's one row under the title: "6:30 pm to 9:00 pm · Area one".
     */
    public function whenAndWhere(): string
    {
        return $this->place === '' ? $this->when() : $this->when().' · '.$this->place;
    }

    /**
     * The day the line stands on, as `Y-m-d`, which the list groups by.
     */
    public function day(): string
    {
        return $this->starts->format('Y-m-d');
    }
}
