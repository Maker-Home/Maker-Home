<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventInclude;
use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Events\EventType;
use App\Enums\Events\WaitlistMode;
use App\Enums\Payments\PaymentPluginUse;
use App\Http\Resources\Courses\WhoCanCome;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\EventChangeRequests\PendingChangeRequest;
use App\Http\Resources\EventListings\EventListing;
use App\Http\Resources\Events\EventAccess;
use App\Http\Resources\Events\EventLink;
use App\Http\Resources\Events\EventPicture;
use App\Http\Resources\Events\EventRangeCounts;
use App\Http\Resources\Events\EventRecurrence;
use App\Http\Resources\Events\PricingLevel;
use App\Http\Resources\InstructorPay\EventPayArrangement;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Reference;
use App\Services\Events\EventAudiences;
use App\Support\Contract\Derived;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * An event as the calendar answers it (docs/design.md EVT-1, EVT-2, EVT-5, EVT-6, EVT-8, EVT-12, EVT-15,
 * EVT-28, EVT-29, EVT-11, EVT-38): what it is, its picture, where and when, who teaches it, how a person comes, how its seats
 * stand, its pricing levels and which price the caller would pay, what the checkout of its seats will ask, what it asks, and whether it was moved or canceled. It
 * names no person but those who teach it, and never carries an online event's link. A list, a week and a month are this one answer drawn three ways.
 *
 * Every event is answered in this one shape whatever its type (R570): a class's title, text, categories,
 * who can come are its course's, read at the moment of the answer, a class always asks the agreements, and its course is named.
 *
 * To a caller outside the audience of an event for members, the same answer is short (docs/design.md
 * EVT-2, R402, SEC-6, EVT-33): its id, its title, who can come, its start and its end, its canceling where it is
 * canceled, whether it is over, when it last moved without why, a class's course, which anyone reads
 * (EVT-17), and, read by its id, the words that say
 * who it is for, with `whole` false, so that a class pass's page can say the class is over or moved; every other field is left
 * out, so nothing of its seats, price, text, terms or registering is given, but to a caller who
 * teaches it: they are told `yours`, what concerns teaching it and, of registering, what is so for them as
 * for any person outside its audience (EVT-11), and, where they may set its links, whether it is one of a run. Every field left out of the short answer is one the
 * contract marks as one that may be absent.
 *
 * A caller who reads every event, the admins who run events (docs/design.md ADM-1, EVT-26, EVT-29), is
 * answered every event whole, a draft and a private one included, with the facts that manage it: where it
 * stands, its online link, when it was made and published, its run and how it recurs, what its registrations open, which of
 * its instructors are not certified to teach it, whether they may take its attendance, and, read by its id,
 * where it is posted. To such a caller who sees money, how its instructors are paid (INS-3); to one who
 * reads the tax table, which of a general event's lines are set apart in a tax class (PAY-67). Each of these
 * is left out for every other caller, and is null to such a caller where it has no value. How its
 * instructors are paid and its tax classes are left out too for a caller who sees money and does not read
 * every event, who was never given them, and the tax classes of a class, which its course sets apart.
 * Giving these facts is no use of a role (PRM-8): they are decided without stamping one, and the role that
 * reads every event is stamped used only where an answer gives a draft or a private event
 * ({@see EventAudiences::stampWhereHidden()}).
 */
final readonly class CalendarEvent
{
    /**
     * @param  PublicId  $id  The event's id.
     * @param  string  $title  What it is called.
     * @param  WhoCanCome  $whoCanCome  Who can come: who it is for and the line for every age band; a class's is its course's.
     * @param  \DateTimeInterface  $startsAt  Its start, a moment in UTC.
     * @param  \DateTimeInterface  $endsAt  Its end, later than its start.
     * @param  string  $startsOn  The day it starts on in the organization's time zone, `Y-m-d`, which is the day the calendar lists it under.
     * @param  bool  $whole  Whether the whole event is answered; false for an event for members answered to a caller outside its audience, which carries no field but its id, title, who can come, its start and end, its canceling, where it is held without its address or words, whether it is over, its last move without its reason, read by its id the words that say who it is for, and to a caller who teaches it what it is to them.
     * @param  ?CalendarCancellation  $cancellation  Its canceling; left out while it is not canceled.
     * @param  ?string  $forWhom  The plain sentence that says who it is for; given only in the short answer of the read by its id.
     * @param  ?string  $description  What it is, written in Markdown as a document's text is (CNT-7): a class's is its course's; left out of the short answer.
     * @param  ?string  $descriptionText  The description as plain text, for a place that takes no Markdown: each block on a line of its own, the marks removed and a link's text kept; empty where the description is; left out of the short answer.
     * @param  ?EventType  $type  A class of a course, or a general event; left out of the short answer.
     * @param  ?CalendarNamed  $course  The course a class teaches, given in the short answer too, since anyone reads a course (EVT-17); left out for a general event.
     * @param  ?list<CalendarNamed>  $categories  Its categories, one or more; left out of the short answer.
     * @param  ?CalendarPlace  $place  Where it is; left out for a draft with no place yet, and of the short answer.
     * @param  ?list<CalendarArea>  $areas  The areas it books, in the order named, each with its part; none for a place that is no area; left out of the short answer, which gives no place.
     * @param  ?EventRegistration  $registration  How a person comes: registration none is a thing to simply come to, and free; left out of the short answer.
     * @param  ?CalendarSeats  $seats  How its seats stand; left out of the short answer.
     * @param  ?list<PricingLevel>  $pricingLevels  Its pricing levels, in order, each with the member's price and the nonmember's both and whether it is sold out (EVT-43): a class's its course's. A retired level is answered only to a caller who reads every event. Where there is one, no page names it. Left out of the short answer.
     * @param  ?EventPriceFor  $priceFor  Which of each level's two prices the caller would pay today; left out of the short answer.
     * @param  ?Money  $lowestPrice  The least the caller would pay for a seat with its materials, across the levels not retired and not sold out, which a list shows as "from" that amount where there are several; null where every level is sold out. Left out of the short answer.
     * @param  ?bool  $severalPricingLevels  Whether it offers several levels, so a person chooses one; left out of the short answer.
     * @param  ?PaymentPluginUse  $checkoutUse  What the checkout of a purchase of seats at this event is for, the use listPaymentPlugins is asked with: singlePayments, since a purchase of seats saves no card; the purchase of seats opened answers the same. The same for every caller: given where registration is here and a seat at it can cost anything, a member's price, a nonmember's price or a materials fee of a level above zero; left out otherwise, and of the short answer.
     * @param  ?bool  $savesMethod  Whether that purchase saves the card entered, so only a plugin that saves one is offered: false, since a seat is paid once. Given where checkoutUse is.
     * @param  ?list<CalendarAsk>  $asks  What it asks of a person who comes, in the server's words; left out of the short answer.
     * @param  ?bool  $agreementsAsked  Whether it asks the agreements required for classes and events, then those the place it is held in requires: its area's and each area's above it; held elsewhere or with no place, what the areas at the top list; online, none. True for a class, a general event's own; a class's course's documents are asked either way. Left out of the short answer.
     * @param  ?list<CalendarToSign>  $agreements  What it asks to be signed, in order, each document once at its current version: where agreementsAsked is true and it is not held online, the agreements required for classes and events, then those its place requires; then a class's course's documents that must be signed. Empty where it asks nothing; left out of the short answer.
     * @param  ?bool  $dateOfBirthAsked  Whether a person who registers without signing in is asked their date of birth: true where some age band's line is not alone; left out of the short answer.
     * @param  ?bool  $over  Whether it has ended.
     * @param  ?bool  $started  Whether it has started, read at the moment of the answer: true from its start on; left out of the short answer.
     * @param  ?CalendarMove  $move  Its last move after it was published; left out for none. The short answer gives no reason.
     * @param  ?CalendarTerms  $terms  Its terms for registering and canceling; left out of the short answer.
     * @param  ?CalendarYours  $yours  What it is to the signed-in caller; left out for a caller nobody signed in, on the admins' answer, and of the short answer but to a caller who teaches the event.
     * @param  ?string  $note  A word for this one event, as plain text; left out for none, and of the short answer.
     * @param  ?int  $guestLimit  How many guests one registration may bring now, 0 to 8: the number set, or 0 while the event takes none; left out of the short answer.
     * @param  ?WaitlistMode  $waitlistMode  How its waiting list gives out a seat that frees, the way in force: its own, or the organization's default; left out of the short answer.
     * @param  ?list<CalendarInstructor>  $instructors  The people who teach it, by name, eight at most; empty for none, and left out of the short answer.
     * @param  ?int  $registeredCount  How many registrations it has that are not canceled, people registered by name; left out for a caller who may not read its roster.
     * @param  ?int  $registeredGuestCount  How many guests those registrations bring; left out for a caller who may not read its roster.
     * @param  ?int  $checkedInCount  How many people registered by name are checked in; left out for a caller who may not read its roster.
     * @param  ?int  $noShowCount  How many are marked no-shows; left out for a caller who may not read its roster.
     * @param  ?int  $guestsCheckedInCount  How many guests came with the people checked in; left out for a caller who may not read its roster.
     * @param  ?string  $rosterType  The key of the roster type in force, which page its instructors use for its people: a class's course's where that type is declared, and the standard roster otherwise, a general event's included; left out for a caller who may not read its roster.
     * @param  ?\DateTimeInterface  $attendanceSubmittedAt  When its attendance was submitted, to a caller who may read its roster; left out before that, and for any other caller.
     * @param  ?\DateTimeInterface  $teachingClosedAt  When the class closed to its instructors, its attendance not submitted: the organization's number of days after it ended, from which they read no roster and change no mark (EVT-11). Given to a caller named as one of its instructors once it has passed, while its attendance is not submitted; left out otherwise, and for any other caller.
     * @param  ?EventPicture  $picture  Its picture, which its page and the calendar show: the URL of its read at the event's address, with its id, width and height; a general event's own, and a class's its course's, under the course picture's id. Left out where it has none, of the short answer and of the answer an event walk-in code gives.
     * @param  ?list<DocumentSummary>  $documents  The documents a class's course carries, such as a handout, that the caller may read, in the course's order, beside its course's picture: empty where there are none or the caller may read none; left out for a general event, and of the short answer (CNT-7).
     * @param  ?list<EventLink>  $links  The links it lists of its own, such as an instructor's slides or a video, in order, after its course's documents: given to a person whose registration for it is confirmed and not canceled, the guardian of such a person under 18, the people named to teach it and a caller who reads every event, and once it is canceled to the last alone; empty where it lists none, and left out for every other caller and of the short answer (EVT-11).
     * @param  ?bool  $inRun  Whether it is one of a repeating run, so that a change of its links may reach this and following events or all events (EVT-15): true where its run holds another event, or it keeps a recurrence that has made no other event yet. Given to a caller who reads every event, and to one who may set its links now (`yours.maySetLinks`), the short answer to its instructor included; left out for every other caller, who is told nothing of a run (EVT-11).
     * @param  ?PendingChangeRequest  $pendingChangeRequest  The request to move or cancel it that waits for an admin, by its id and type, to an instructor of the class and an admin who runs events; left out where none waits, and for any other caller.
     * @param  ?list<Reference>  $requiredCertifications  The certifications a person must hold, current or due for renewal, before registering for a class: its course's, by name; empty for a general event, and left out of the short answer.
     * @param  ?list<Reference>  $grantedCertifications  The certifications completing a class grants: its course's, by name; empty for a general event or a course that grants none, and left out of the short answer.
     * @param  ?EventState  $state  Where it stands, worked out from its moments; given only to a caller who reads every event.
     * @param  ?bool  $private  Whether it is a private use of an area, canceled or not; given only to a caller who reads every event.
     * @param  ?string  $onlineLink  The link of an online event; null for any other event. Given only to a caller who reads every event.
     * @param  ?\DateTimeInterface  $recordedAt  When a class that is over or canceled recorded what it ran at from its course, which it answers from then on; null while it follows its course, and for a general event. Given only to a caller who reads every event.
     * @param  ?\DateTimeInterface  $createdAt  When it was made; given only to a caller who reads every event.
     * @param  ?\DateTimeInterface  $publishedAt  When it was published; null for none. Given only to a caller who reads every event.
     * @param  ?PublicId  $firstOfRunId  The first event of its run, for a repeat; null for any other. Given only to a caller who reads every event.
     * @param  ?string  $runEndsOn  For an event of a run, the day its last event that is not canceled starts, `Y-m-d` where the organization is; null for an event of no run. Given only to a caller who reads every event.
     * @param  ?EventRecurrence  $recurrence  How its run recurs, in the calendar standard's terms, as the run's first event keeps it; null for an event of no run, or of a run made before its rule was kept. Given only to a caller who reads every event.
     * @param  ?EventAccess  $access  What its registrations let their holders into, as an admin set it; given only to a caller who reads every event.
     * @param  ?bool  $waitlistModeOwn  Whether it states how its waiting list works itself; false where it follows the organization's default. Given only to a caller who reads every event.
     * @param  ?list<PublicId>  $instructorsNotCertified  Its instructors whose holding of its course's instructor certification does not count now, expired, lapsed, revoked or ended, by name: the class keeps them (CERT-11). Empty for an event of no course, and for one all of whose instructors hold it. Given only to a caller who reads every event.
     * @param  ?bool  $mayTakeAttendance  Whether the caller may take its attendance now: as one of its instructors, with their roles' powers live and a token that carries their roles, or by a role that takes every event's; false for a key; null for a caller who may not read its roster. Given only to a caller who reads every event.
     * @param  ?bool  $maySubmitAttendance  Whether the caller may submit its attendance now (`submitEventAttendance`), as they may take it; false for a key; null for a caller who may not read its roster. Given only to a caller who reads every event.
     * @param  ?EventPayArrangement  $payArrangement  How its instructors are paid, as in force, with each one's share, and once its attendance is submitted as it was then; given only to a caller who reads every event and holds the permission to read the pay of instructors or to set it.
     * @param  ?list<EventListing>  $listings  Where it is posted, one for each place it has, by the place's name: until it is published every place an event can be posted to now, each not posted yet; once published those of its run, written for each place in use as it is published, moments after it. A repeat answers its run's. Given by the read alone, only to a caller who reads every event.
     * @param  ?EventRangeCounts  $ranges  How many events, and how many people registered on them, a cancel or a move would change for each of the three choices: this event, this and following events, and all events of its run, the last two null for an event of no run. Given by the read alone, only to a caller who reads every event.
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The lines of a general event set apart in a tax class of their own (PAY-67), level by level, each naming its level, its seat (`classSeat`) before its materials fee (`materialsFee`); empty where none is, and left out for a class, whose lines its course sets apart. Given only to a caller who reads every event and holds the permission to read the tax table or to manage it.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (R577). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<EventInclude>  $includable  Every include this caller may be given for this event, asked for or not, one that waits among them (R579). Given only by a read that sent `include`.
     * @param  ?list<EventInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (R579). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public WhoCanCome $whoCanCome,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public string $startsOn,
        public bool $whole,
        #[MayBeLeftOut] public ?CalendarCancellation $cancellation = null,
        #[MayBeLeftOut] public ?string $forWhom = null,
        #[MayBeLeftOut] public ?string $description = null,
        #[MayBeLeftOut] public ?string $descriptionText = null,
        #[MayBeLeftOut] public ?EventType $type = null,
        #[MayBeLeftOut] public ?CalendarNamed $course = null,
        #[MayBeLeftOut] public ?array $categories = null,
        #[MayBeLeftOut] public ?CalendarPlace $place = null,
        #[MayBeLeftOut] public ?array $areas = null,
        #[MayBeLeftOut] public ?EventRegistration $registration = null,
        #[MayBeLeftOut] #[Derived] public ?CalendarSeats $seats = null,
        #[MayBeLeftOut] public ?array $pricingLevels = null,
        #[MayBeLeftOut] #[Derived] public ?EventPriceFor $priceFor = null,
        #[MayBeLeftOut] #[Derived] public ?Money $lowestPrice = null,
        #[MayBeLeftOut] public ?bool $severalPricingLevels = null,
        #[MayBeLeftOut] #[Derived] public ?PaymentPluginUse $checkoutUse = null,
        #[MayBeLeftOut] #[Derived] public ?bool $savesMethod = null,
        #[MayBeLeftOut] public ?array $asks = null,
        #[MayBeLeftOut] public ?bool $agreementsAsked = null,
        #[MayBeLeftOut] #[Derived] public ?array $agreements = null,
        #[MayBeLeftOut] public ?bool $dateOfBirthAsked = null,
        #[MayBeLeftOut] #[Derived] public ?bool $over = null,
        #[MayBeLeftOut] #[Derived] public ?bool $started = null,
        #[MayBeLeftOut] public ?CalendarMove $move = null,
        #[MayBeLeftOut] public ?CalendarTerms $terms = null,
        #[MayBeLeftOut] #[Derived] public ?CalendarYours $yours = null,
        #[MayBeLeftOut] public ?string $note = null,
        #[MayBeLeftOut] public ?int $guestLimit = null,
        #[MayBeLeftOut] #[References('certification')] public ?array $requiredCertifications = null,
        #[MayBeLeftOut] #[References('certification')] public ?array $grantedCertifications = null,
        #[MayBeLeftOut] public ?WaitlistMode $waitlistMode = null,
        #[MayBeLeftOut] public ?array $instructors = null,
        #[MayBeLeftOut] #[Derived] public ?int $registeredCount = null,
        #[MayBeLeftOut] #[Derived] public ?int $registeredGuestCount = null,
        #[MayBeLeftOut] #[Derived] public ?int $checkedInCount = null,
        #[MayBeLeftOut] #[Derived] public ?int $noShowCount = null,
        #[MayBeLeftOut] #[Derived] public ?int $guestsCheckedInCount = null,
        #[MayBeLeftOut] public ?string $rosterType = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $attendanceSubmittedAt = null,
        #[MayBeLeftOut] #[Derived] public ?\DateTimeInterface $teachingClosedAt = null,
        #[MayBeLeftOut] #[Derived] public ?PendingChangeRequest $pendingChangeRequest = null,
        #[MayBeLeftOut] public ?EventPicture $picture = null,
        #[MayBeLeftOut] public ?array $documents = null,
        #[MayBeLeftOut] public ?array $links = null,
        #[MayBeLeftOut] public ?bool $inRun = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] #[Derived] public ?EventState $state = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?bool $private = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?string $onlineLink = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?\DateTimeInterface $recordedAt = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?\DateTimeInterface $createdAt = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?\DateTimeInterface $publishedAt = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?PublicId $firstOfRunId = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] #[Derived] public ?string $runEndsOn = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?EventRecurrence $recurrence = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?EventAccess $access = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?bool $waitlistModeOwn = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] #[Derived] public ?array $instructorsNotCertified = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] #[Derived] public ?bool $mayTakeAttendance = null,
        #[ShownWith(Permission::EventsEventView, countsAsUse: false)] #[Derived] public ?bool $maySubmitAttendance = null,
        #[MayBeLeftOut, ShownWith(Permission::MoneyPersonEarningView, Permission::MoneyPayArrangementEdit, countsAsUse: false)] public ?EventPayArrangement $payArrangement = null,
        /** @var ?list<EventListing> Where it is posted, one for each place it has, by the place's name: until it is published every place an event can be posted to now, each not posted yet; once published those of its run, written for each place in use as it is published, moments after it. A repeat answers its run's. Given by the read alone, only to a caller who reads every event. */
        #[MayBeLeftOut, ReadAlone, ShownWith(Permission::EventsEventView, countsAsUse: false)] public ?array $listings = null,
        /** @var ?EventRangeCounts How many events, and how many people registered on them, a cancel or a move would change for each of the three choices: this event, this and following events, and all events of its run, the last two null for an event of no run. Given by the read alone, only to a caller who reads every event. */
        #[MayBeLeftOut, ReadAlone, ShownWith(Permission::EventsEventView, countsAsUse: false)] #[Derived] public ?EventRangeCounts $ranges = null,
        /** @var ?list<LineTypeTaxClass> The lines of a general event set apart in a tax class of their own (PAY-67), level by level, each naming its level, its seat (`classSeat`) before its materials fee (`materialsFee`); empty where none is, and left out for a class, whose lines its course sets apart. Given only to a caller who reads every event and holds the permission to read the tax table or to manage it. */
        #[MayBeLeftOut, ShownWith(Permission::MoneyTaxTableView, Permission::MoneyTaxClassEdit, countsAsUse: false)] public ?array $taxClasses = null,
        /** @var ?int Until how many hours before it starts a person changes the pricing level of their own registration, their child's, or one they registered and paid for, as it states it: its course's for a class, its own for a general event (EVT-44); left out where it states none, for the setting eventPricingLevelChangeHoursBefore where pricingLevelChangeAllowed is true, and of the short answer. A registration's mayChangePricingLevel gives the rule in force. */
        #[MayBeLeftOut] public ?int $pricingLevelChangeHoursBefore = null,
        /** @var ?bool Whether a person changes the pricing level of their own registration at all: its course's for a class, its own for a general event; false allows no change, whatever the setting says (EVT-44). Left out of the short answer. */
        #[MayBeLeftOut] public ?bool $pricingLevelChangeAllowed = null,
        /** @var ?int How many hours before it starts registration closes, as the event states it (EVT-7); left out where it states none, for the setting eventRegistrationClosesHoursBefore, and of the short answer. `terms` gives the hours in force. */
        #[MayBeLeftOut] public ?int $registrationClosesHoursBefore = null,
        /** @var ?int The hours before it starts until which a cancel gives back everything, as the event states them (EVT-7); left out where it states none, for the setting eventCancelHoursBefore, and of the short answer. */
        #[MayBeLeftOut] public ?int $cancelHoursBefore = null,
        /** @var ?int The cancellation fee after that, in whole percent of what was paid, as the event states it (EVT-7); left out where it states none, for the setting eventCancellationFeePercent, and of the short answer. */
        #[MayBeLeftOut] public ?int $cancellationFeePercent = null,
        /** @var ?list<string> The ids of the Store items it lists, in the order they are shown, those the Store does not show among them: its course's for a class, its own for a general event; empty where it lists none (EVT-45). listItems kept to it answers them. Given by the read of the event and by the list kept to the caller's own events (`mine`), which My registrations reads; left out of every other list and of the short answer. */
        #[MayBeLeftOut] public ?array $itemIds = null,
        /** @var ?bool Whether a person's cancel after the full-refund deadline gives back nothing of the materials fee: its course's for a class, its own for a general event (EVT-7). Left out of the short answer. */
        #[MayBeLeftOut] public ?bool $keepsMaterialsFee = null,
        /** @var array<string, object> */
        #[IncludeDependent(EventInclude::class)] public ?array $included = null,
        /** @var list<EventInclude> */
        #[IncludeDependent(EventInclude::class)] public ?array $includable = null,
        /** @var list<EventInclude> */
        #[IncludeDependent(EventInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The event with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of an event among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<EventInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof EventInclude));
    }
}
