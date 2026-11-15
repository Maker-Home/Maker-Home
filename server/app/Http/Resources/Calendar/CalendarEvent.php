<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventKind;
use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Support\PublicId;

/**
 * An event as the calendar answers it (docs/design.md EVT-1, EVT-2, EVT-5, EVT-6, EVT-8, EVT-12, EVT-15,
 * EVT-28, EVT-29): what it is, where and when, how a person comes, how its seats stand, its prices and
 * which the caller would pay, what it asks, and whether it was moved or canceled. It names no person and
 * never carries an online event's link. A list, a week and a month are this one answer drawn three ways.
 */
final readonly class CalendarEvent
{
    /**
     * @param  PublicId  $id  The event's id.
     * @param  string  $title  What it is called.
     * @param  string  $description  Plain text, which a client shows as the text it is.
     * @param  EventKind  $kind  A class of a course, or a general event.
     * @param  ?CalendarNamed  $course  The course a class teaches; null for a general event.
     * @param  list<CalendarNamed>  $categories  Its categories, one or more.
     * @param  EventAudience  $audience  Who it is for.
     * @param  ?CalendarPlace  $place  Where it is; null only for a draft with no place yet.
     * @param  list<CalendarMeeting>  $meetings  Every meeting, the first first; more than one is a series.
     * @param  EventRegistration  $registration  How a person comes: registration none is a thing to simply come to, and free.
     * @param  CalendarSeats  $seats  How its seats stand.
     * @param  CalendarPrices  $prices  Its prices, the member's and the nonmember's both.
     * @param  EventPriceFor  $priceFor  Which of the two the caller would pay today.
     * @param  list<CalendarAsk>  $asks  What it asks of a person who comes, in the server's words.
     * @param  list<CalendarAgeLine>  $ageLines  A line for every age band as the bands are set now, the youngest first.
     * @param  bool  $waiverAsked  Whether it asks the liability waiver.
     * @param  bool  $over  Whether its last meeting has ended.
     * @param  ?CalendarMove  $move  Its last move after it was published; null for none.
     * @param  ?CalendarCancellation  $cancellation  Its canceling; null while it is not canceled.
     * @param  CalendarTerms  $terms  Its terms for registering and canceling.
     * @param  ?CalendarYours  $yours  What it is to the signed-in caller; null for a caller nobody signed in, and on the admins' answer.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public string $description,
        public EventKind $kind,
        public ?CalendarNamed $course,
        public array $categories,
        public EventAudience $audience,
        public ?CalendarPlace $place,
        public array $meetings,
        public EventRegistration $registration,
        public CalendarSeats $seats,
        public CalendarPrices $prices,
        public EventPriceFor $priceFor,
        public array $asks,
        public array $ageLines,
        public bool $waiverAsked,
        public bool $over,
        public ?CalendarMove $move,
        public ?CalendarCancellation $cancellation,
        public CalendarTerms $terms,
        public ?CalendarYours $yours,
    ) {}
}
