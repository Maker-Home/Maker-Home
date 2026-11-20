<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventType;
use App\Enums\Events\WaitlistMode;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Courses\WhoCanCome;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\EventChangeRequests\PendingChangeRequest;
use App\Http\Resources\Events\EventPicture;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * An event as the calendar answers it (docs/design.md EVT-1, EVT-2, EVT-5, EVT-6, EVT-8, EVT-12, EVT-15,
 * EVT-28, EVT-29, EVT-11, EVT-38): what it is, its picture, where and when, who teaches it, how a person comes, how its seats
 * stand, its prices and which the caller would pay, what it asks, and whether it was moved or canceled. It
 * names no person but those who teach it, and never carries an online event's link. A list, a week and a month are this one answer drawn three ways.
 *
 * Every event is answered in this one shape whatever its type (R570): a class's title, text, categories,
 * who can come and the waiver are its course's, read at the moment of the answer, and its course is named.
 *
 * To a caller outside the audience of an event for members, the same answer is short (docs/design.md
 * EVT-2, R402, SEC-6): its id, its title, who can come, its meetings, its canceling where it is canceled
 * and, read by its id, the words that say who it is for, with `whole` false; every other field is left
 * out, so nothing of its seats, price, place, text, terms or registering is given, but to a caller who
 * teaches it: they are told `yours`, what concerns teaching it and, of registering, what is so for them as
 * for any person outside its audience (EVT-11). Every field left out of the short answer is one the
 * contract marks as one that may be absent.
 */
final readonly class CalendarEvent
{
    /**
     * @param  PublicId  $id  The event's id.
     * @param  string  $title  What it is called.
     * @param  WhoCanCome  $whoCanCome  Who can come: who it is for and the line for every age band; a class's is its course's.
     * @param  list<CalendarMeeting>  $meetings  Every meeting, the first first; more than one is a series.
     * @param  bool  $whole  Whether the whole event is answered; false for an event for members answered to a caller outside its audience, which carries no field but its id, title, who can come, meetings, its canceling, read by its id the words that say who it is for, and to a caller who teaches it what it is to them.
     * @param  ?CalendarCancellation  $cancellation  Its canceling; left out while it is not canceled.
     * @param  ?string  $forWhom  The plain sentence that says who it is for; given only in the short answer of the read by its id.
     * @param  ?string  $description  Plain text, which a client shows as the text it is; left out of the short answer.
     * @param  ?EventType  $type  A class of a course, or a general event; left out of the short answer.
     * @param  ?CalendarNamed  $course  The course a class teaches; left out for a general event, and of the short answer.
     * @param  ?list<CalendarNamed>  $categories  Its categories, one or more; left out of the short answer.
     * @param  ?CalendarPlace  $place  Where it is; left out only for a draft with no place yet, and of the short answer.
     * @param  ?EventRegistration  $registration  How a person comes: registration none is a thing to simply come to, and free; left out of the short answer.
     * @param  ?CalendarSeats  $seats  How its seats stand; left out of the short answer.
     * @param  ?CalendarPrices  $prices  Its prices, the member's and the nonmember's both; left out of the short answer.
     * @param  ?EventPriceFor  $priceFor  Which of the two the caller would pay today; left out of the short answer.
     * @param  ?list<CalendarAsk>  $asks  What it asks of a person who comes, in the server's words; left out of the short answer.
     * @param  ?bool  $waiverAsked  Whether it asks the liability waiver; left out of the short answer.
     * @param  ?bool  $dateOfBirthAsked  Whether a person who registers without signing in is asked their date of birth: true where some age band's line is not alone; left out of the short answer.
     * @param  ?bool  $over  Whether its last meeting has ended; left out of the short answer.
     * @param  ?CalendarMove  $move  Its last move after it was published; left out for none, and of the short answer.
     * @param  ?CalendarTerms  $terms  Its terms for registering and canceling; left out of the short answer.
     * @param  ?CalendarYours  $yours  What it is to the signed-in caller; left out for a caller nobody signed in, on the admins' answer, and of the short answer but to a caller who teaches the event.
     * @param  ?string  $note  A word for this one event, as plain text; left out for none, and of the short answer.
     * @param  ?int  $guestLimit  How many guests one registration may bring now, 0 to 8: the number set, or 0 while the event takes none; left out of the short answer.
     * @param  ?WaitlistMode  $waitlistMode  How its waiting list gives out a seat that frees, the way in force: its own, or the organization's default; left out of the short answer.
     * @param  ?list<CalendarInstructor>  $instructors  The people who teach it, by name, eight at most; empty for none, and left out of the short answer.
     * @param  ?int  $registeredCount  How many registrations it has that are not canceled, people registered by name; left out for a caller who may not read its roster.
     * @param  ?int  $registeredGuestCount  How many guests those registrations bring; left out for a caller who may not read its roster.
     * @param  ?string  $rosterType  The key of the roster type in force, which page its instructors use for its people: a class's course's where that type is declared, and the standard roster otherwise, a general event's included; left out for a caller who may not read its roster.
     * @param  ?\DateTimeInterface  $attendanceSubmittedAt  When its attendance was submitted, to a caller who may read its roster; left out before that, and for any other caller.
     * @param  ?\DateTimeInterface  $teachingClosedAt  When the class closed to its instructors, its attendance not submitted: the organization's number of days after its last meeting ended, from which they read no roster and change no mark (EVT-11). Given to a caller named as one of its instructors once it has passed, while its attendance is not submitted; left out otherwise, and for any other caller.
     * @param  ?EventPicture  $picture  Its picture, which its page and the calendar show, read by its own operation as a file at the event's address: a general event's own, and a class's its course's, under the course picture's id; left out for none, and of the short answer.
     * @param  ?list<DocumentSummary>  $documents  The documents a class's course carries, such as a handout, that the caller may read, in the course's order, beside its course's picture: empty where there are none or the caller may read none; left out for a general event, and of the short answer (CNT-7).
     * @param  ?PendingChangeRequest  $pendingChangeRequest  The request to move or cancel it that waits for an admin, by its id and type, to an instructor of the class and an admin who runs events; left out where none waits, and for any other caller.
     * @param  ?list<CertificationSummary>  $requiredCertifications  The certifications a person must hold, current or due for renewal, before registering for a class: its course's, by name; empty for a general event, and left out of the short answer.
     * @param  ?list<CertificationSummary>  $grantedCertifications  The certifications completing a class grants: its course's, by name; empty for a general event or a course that grants none, and left out of the short answer.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public WhoCanCome $whoCanCome,
        public array $meetings,
        public bool $whole,
        #[MayBeLeftOut] public ?CalendarCancellation $cancellation = null,
        #[MayBeLeftOut] public ?string $forWhom = null,
        #[MayBeLeftOut] public ?string $description = null,
        #[MayBeLeftOut] public ?EventType $type = null,
        #[MayBeLeftOut] public ?CalendarNamed $course = null,
        #[MayBeLeftOut] public ?array $categories = null,
        #[MayBeLeftOut] public ?CalendarPlace $place = null,
        #[MayBeLeftOut] public ?EventRegistration $registration = null,
        #[MayBeLeftOut] public ?CalendarSeats $seats = null,
        #[MayBeLeftOut] public ?CalendarPrices $prices = null,
        #[MayBeLeftOut] public ?EventPriceFor $priceFor = null,
        #[MayBeLeftOut] public ?array $asks = null,
        #[MayBeLeftOut] public ?bool $waiverAsked = null,
        #[MayBeLeftOut] public ?bool $dateOfBirthAsked = null,
        #[MayBeLeftOut] public ?bool $over = null,
        #[MayBeLeftOut] public ?CalendarMove $move = null,
        #[MayBeLeftOut] public ?CalendarTerms $terms = null,
        #[MayBeLeftOut] public ?CalendarYours $yours = null,
        #[MayBeLeftOut] public ?string $note = null,
        #[MayBeLeftOut] public ?int $guestLimit = null,
        #[MayBeLeftOut] public ?array $requiredCertifications = null,
        #[MayBeLeftOut] public ?array $grantedCertifications = null,
        #[MayBeLeftOut] public ?WaitlistMode $waitlistMode = null,
        #[MayBeLeftOut] public ?array $instructors = null,
        #[MayBeLeftOut] public ?int $registeredCount = null,
        #[MayBeLeftOut] public ?int $registeredGuestCount = null,
        #[MayBeLeftOut] public ?string $rosterType = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $attendanceSubmittedAt = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $teachingClosedAt = null,
        #[MayBeLeftOut] public ?PendingChangeRequest $pendingChangeRequest = null,
        #[MayBeLeftOut] public ?EventPicture $picture = null,
        #[MayBeLeftOut] public ?array $documents = null,
    ) {}
}
