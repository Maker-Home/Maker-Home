<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ChangeEventRequest;
use App\ApiClient\CreateEventRequest;
use App\ApiClient\CreateEventRequestMeetings;
use App\ApiClient\CreateEventRequestMeetingsAreas;
use App\ApiClient\CreateEventRequestPlace;
use App\ApiClient\EventAccessInput;
use App\ApiClient\EventAudience;
use App\ApiClient\EventPlaceType;
use App\ApiClient\EventRange;
use App\ApiClient\EventRegistration;
use App\ApiClient\Omitted;
use App\ApiClient\PricingLevelInput;
use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RepeatEventRequest;
use App\ApiClient\RepeatEventRequestRecurrence;
use App\ApiClient\SetEventMeetingsRequest;
use App\ApiClient\SetEventMeetingsRequestMeetings;
use App\ApiClient\SetEventMeetingsRequestMeetingsAreas;
use App\ApiClient\SetEventMeetingsRequestPlace;
use App\ApiClient\WaitlistMode;
use App\Http\Controllers\Admin\Events\Listings\ListingChoices;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\Events\MeetingAreaRows;
use App\Support\Admin\Events\MonthlyRepeat;
use App\Support\Admin\Events\PricingLevelForm;
use App\Support\Admin\Events\RepeatEnd;
use App\Support\Admin\Events\RepeatPreset;
use App\Support\Admin\Events\RepeatStart;
use App\Support\Admin\Events\TermsForm;
use App\Support\Admin\Events\WhoCanComeForm;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The event forms' fields as the events operations take them (createEvent, changeEvent,
 * setEventMeetings, repeatEvent; docs/design.md W-39, EVT-15).
 *
 * A field left empty is sent as no value at all, so the server fills it: from the event it starts from
 * where one is named (decision 24 of the events plan). The frontend fills nothing itself. What does not
 * fit is not sent: no price and no seat limit where people just come, no
 * nonmember's price for an event for members, and for a class none of its course's facts, its title,
 * text, categories, who can come, pricing levels and seats, which the server refuses for a
 * class (EVT-1, R570), whatever the form held when script was off.
 *
 * A time is typed as a day and a time of day where the organization is, and read into a moment in UTC
 * by {@see OrganizationTime}, the one class that knows the zone; a time the clocks skip is refused on its
 * field there. An amount is typed in whole units of the organization's currency ({@see MoneyAmount}). A
 * number, an amount or a choice that cannot be sent is answered here as the API answers a malformed
 * field, on that field; everything else is the API's to judge.
 *
 * The change form carries, beside each field, the value its page was drawn with, under {@see DRAWN}; only
 * a field typed otherwise is sent, so a save from a page drawn before another change does not put that
 * change back. Where the event is posted is read by {@see ListingChoices}, and its terms for registering and
 * canceling by {@see TermsForm}, while people register here. When a seat frees stands behind its own switch
 * Use the organization's settings ({@see WAITLIST_FOLLOWS}): on, a new event leaves it out and a change sends
 * null where the event stated its own; off, the choice is sent, on a new event always, on a change where the
 * event followed the organization's way or the choice differs from what the page drew (EVT-31).
 */
final readonly class EventInput
{
    /** The field under which the change form carries the values its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** What the course field sends for a general event, where empty means "left as it would be". */
    public const string NO_COURSE = 'none';

    /** The field in which the page says what type of event it was drawn for, where the course is left as it is. */
    public const string TYPE = 'type';

    /** What {@see TYPE} holds for a class. */
    public const string CLASS_TYPE = 'class';

    /** The field the button Book anyway sends, to save a double booking (EVT-25). */
    public const string DOUBLE_BOOKING = 'allowDoubleBooking';

    /** The field under {@see DRAWN} that lists the id of each meeting the form drew, so one removed is seen. */
    public const string MEETING_IDS = 'meetingIds';

    /** Where, under {@see DRAWN}, the form carries what each meeting's areas said as drawn, by the meeting's id (EVT-25). */
    public const string MEETING_AREAS = 'meetingAreas';

    /**
     * The switch Use the organization's settings of When a seat frees, `1` or `0` after a hidden `0`: on, the
     * event follows the organization's way (EVT-31). The form of an event started from another draws none.
     */
    public const string WAITLIST_FOLLOWS = 'waitlistFollowsOrganizationSettings';

    /** The field of when a repeat ends ({@see RepeatEnd}). */
    public const string REPEAT_ENDS = 'ends';

    /** The field of how the event repeats ({@see RepeatPreset}): empty for "Does not repeat". */
    public const string REPEAT = 'repeat';

    /** The field of how a custom monthly repeat falls ({@see MonthlyRepeat}). */
    public const string MONTHLY = 'monthlyOn';

    /** The field of which events of a run a cancel or a move reaches ({@see EventRange}). */
    public const string RANGE = 'range';

    /**
     * The name the Saves of the page's head send their range by, which the Save takes over the form's choice:
     * a button outside the form is sent before the form's fields, so under the choice's own name the
     * choice, sent after it, would be read in its place where script is off and every Save shows.
     */
    public const string SAVE_RANGE = 'saveRange';

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /** What a person is told of a repeat chosen for an event with no start. */
    private const string NO_START = 'You can\'t repeat an event that has no start time.';

    /**
     * @param  Request  $request  The form's request.
     * @param  OrganizationTime  $time  Reads a typed time in the organization's zone, and gives its currency.
     */
    public function __construct(
        private Request $request,
        private OrganizationTime $time,
    ) {}

    /**
     * The event to make, with a general event's Store items where they differ from what the page drew.
     *
     * @param  EventAccessInput|Omitted  $access  What its registrations open, read from the Access group where it changed.
     * @return CreateEventRequest|Refusal Malformed, on the field, for a choice, a number, an amount or a
     *                                    time that cannot be sent; unavailable when the organization's
     *                                    zone or currency, needed to read one, could not be read.
     */
    public function toCreate(EventAccessInput|Omitted $access = Omitted::Field): CreateEventRequest|Refusal
    {
        PricingLevelForm::keptSeatLimit($this->request);
        $faults = [];
        $general = $this->isGeneral();
        $whoCanCome = $general ? WhoCanComeForm::read($this->request, $faults) : null;
        $audience = $whoCanCome?->audience;
        $registration = $this->choice('registration', EventRegistration::class, $faults);
        $prices = $general ? $this->createPrices($registration, $audience, $faults) : null;
        if ($prices instanceof Refusal) {
            return $prices;
        }
        $seats = $general && $this->fits($registration) ? $this->whole('seats', $faults) : null;
        $keepsFee = $general && $this->fits($registration) ? $this->yesOrNo(PricingLevelForm::KEEPS_FEE, $faults) : null;
        $guests = $this->fits($registration) ? $this->whole('guestLimit', $faults) : null;
        $waitlistMode = $this->fits($registration) ? $this->choice('waitlistMode', WaitlistMode::class, $faults) : null;
        $changeAllowed = null;
        $terms = $this->fits($registration) ? TermsForm::toSend($this->request, null, $faults, $general, $changeAllowed) : [];
        $place = $this->createPlace($faults);
        $meetings = $this->firstMeeting($place?->type === EventPlaceType::Area, $faults);
        if ($meetings instanceof Refusal) {
            return $meetings;
        }
        $agreements = $general ? $this->yesOrNo('agreementsAsked', $faults) : null;
        $private = $this->yesOrNo('private', $faults);
        if ($faults !== []) {
            return self::invalidArgument($faults);
        }
        $categories = $this->values('categoryIds');
        $course = $this->text('courseId');

        return new CreateEventRequest(
            title: ! $general || $this->text('title') === '' ? Omitted::Field : $this->text('title'),
            description: ! $general || $this->text('description') === '' ? Omitted::Field : $this->text('description'),
            categoryIds: ! $general || $categories === [] ? Omitted::Field : $categories,
            courseId: match ($course) {
                '' => Omitted::Field,
                self::NO_COURSE => null,
                default => $course,
            },
            private: $private ?? Omitted::Field,
            note: $this->text('note') === '' ? Omitted::Field : $this->text('note'),
            registration: $registration ?? Omitted::Field,
            seats: $seats ?? Omitted::Field,
            pricingLevelChangeHoursBefore: $terms[TermsForm::CHANGE] ?? Omitted::Field,
            pricingLevelChangeAllowed: $changeAllowed ?? Omitted::Field,
            keepsMaterialsFee: $keepsFee === true ? true : Omitted::Field,
            guestLimit: $guests ?? Omitted::Field,
            waitlistMode: $this->fits($registration) ? $this->waitlistModeToSend($waitlistMode, true) : Omitted::Field,
            cancelHoursBefore: array_key_exists(TermsForm::CANCEL, $terms) ? $terms[TermsForm::CANCEL] : Omitted::Field,
            cancellationFeePercent: array_key_exists(TermsForm::FEE, $terms) ? $terms[TermsForm::FEE] : Omitted::Field,
            registrationClosesHoursBefore: array_key_exists(TermsForm::CLOSES, $terms) ? $terms[TermsForm::CLOSES] : Omitted::Field,
            pricingLevels: $prices ?? Omitted::Field,
            agreementsAsked: $agreements ?? Omitted::Field,
            whoCanCome: $whoCanCome ?? Omitted::Field,
            fromEventId: $this->text('fromEventId') === '' ? Omitted::Field : $this->text('fromEventId'),
            place: $place ?? Omitted::Field,
            meetings: $meetings === [] ? Omitted::Field : $meetings,
            allowDoubleBooking: $this->doubleBooking(),
            listingChoices: ListingChoices::toCreate($this->request, $general),
            access: $access,
            itemIds: $general ? ListedItemsChoice::toSend($this->request) ?? Omitted::Field : Omitted::Field,
        );
    }

    /**
     * The event's facts to change: each typed otherwise than the page was drawn with, and for an event of a
     * run which of its events take them, as the form's choice sent it (EVT-15). Where a run is posted is
     * set on its first event alone, so it is sent only for this event. What its registrations open, where
     * given, goes with them and follows the same choice.
     *
     * @param  EventAccessInput|Omitted  $access  What its registrations open, read from the Access group where it changed.
     * @return ChangeEventRequest|Refusal|null Malformed, on the field, for a choice, a number or an amount
     *                                         that cannot be sent; null when nothing was changed.
     */
    public function toChange(EventAccessInput|Omitted $access = Omitted::Field): ChangeEventRequest|Refusal|null
    {
        PricingLevelForm::keptSeatLimit($this->request);
        $faults = [];
        $range = $this->choice(self::RANGE, EventRange::class, $faults);
        $alone = $range === null || $range === EventRange::ThisEvent;
        $general = $this->isGeneral();
        $whoCanCome = $general ? WhoCanComeForm::read($this->request, $faults) : null;
        $audience = $whoCanCome?->audience;
        $registration = $this->choice('registration', EventRegistration::class, $faults);
        $agreements = $general ? $this->yesOrNo('agreementsAsked', $faults) : null;
        $private = $this->yesOrNo('private', $faults);
        $fits = $this->fits($registration);
        $ownPrices = $fits && $general && $this->text(self::TYPE) !== self::CLASS_TYPE;
        $seats = $ownPrices ? $this->whole('seats', $faults) : null;
        $keepsFee = $ownPrices ? $this->yesOrNo(PricingLevelForm::KEEPS_FEE, $faults) : null;
        $guests = $fits ? $this->whole('guestLimit', $faults) : null;
        $waitlistMode = $fits ? $this->choice('waitlistMode', WaitlistMode::class, $faults) : null;
        $changeAllowed = null;
        $terms = $fits ? TermsForm::toSend($this->request, is_array($this->request->request->all()[self::DRAWN] ?? null) ? FormInput::group($this->request, self::DRAWN) : [], $faults, $ownPrices, $changeAllowed) : [];
        $prices = $ownPrices ? $this->changePrices($audience, $faults) : Omitted::Field;
        if ($prices instanceof Refusal) {
            return $prices;
        }
        if ($faults !== []) {
            return self::invalidArgument($faults);
        }
        $categories = $this->values('categoryIds');
        sort($categories);
        $course = $this->text('courseId');
        $change = new ChangeEventRequest(
            title: $general && $this->changed('title') ? $this->text('title') : Omitted::Field,
            description: $general && $this->changed('description') ? $this->text('description') : Omitted::Field,
            categoryIds: ! $general || implode(' ', $categories) === $this->text(self::DRAWN.'.categoryIds') ? Omitted::Field : $categories,
            courseId: $this->changed('courseId') ? ($course === '' || $course === self::NO_COURSE ? null : $course) : Omitted::Field,
            private: $private !== null && $this->changed('private') ? $private : Omitted::Field,
            note: $this->changed('note') ? ($this->text('note') === '' ? null : $this->text('note')) : Omitted::Field,
            registration: $registration !== null && $this->changed('registration') ? $registration : Omitted::Field,
            seats: $ownPrices && $this->changed('seats') ? $seats : Omitted::Field,
            pricingLevelChangeHoursBefore: array_key_exists(TermsForm::CHANGE, $terms) ? $terms[TermsForm::CHANGE] : Omitted::Field,
            pricingLevelChangeAllowed: $changeAllowed ?? Omitted::Field,
            keepsMaterialsFee: $keepsFee !== null && $this->changed(PricingLevelForm::KEEPS_FEE) ? $keepsFee : Omitted::Field,
            guestLimit: $guests !== null && $this->changed('guestLimit') ? $guests : Omitted::Field,
            waitlistMode: $fits ? $this->waitlistModeToSend($waitlistMode, false) : Omitted::Field,
            cancelHoursBefore: array_key_exists(TermsForm::CANCEL, $terms) ? $terms[TermsForm::CANCEL] : Omitted::Field,
            cancellationFeePercent: array_key_exists(TermsForm::FEE, $terms) ? $terms[TermsForm::FEE] : Omitted::Field,
            registrationClosesHoursBefore: array_key_exists(TermsForm::CLOSES, $terms) ? $terms[TermsForm::CLOSES] : Omitted::Field,
            pricingLevels: $prices,
            agreementsAsked: $agreements !== null && $this->changed('agreementsAsked') ? $agreements : Omitted::Field,
            whoCanCome: $whoCanCome !== null && WhoCanComeForm::changed($this->request, $whoCanCome) ? $whoCanCome : Omitted::Field,
            listingChoices: $alone ? ListingChoices::toChange($this->request, $general) : Omitted::Field,
            access: $access,
            itemIds: $general && $this->text(self::TYPE) !== self::CLASS_TYPE ? ListedItemsChoice::toSend($this->request) ?? Omitted::Field : Omitted::Field,
            range: $range ?? Omitted::Field,
        );

        // The choice of events alone is no change.
        return array_diff_key($change->toArray(), ['range' => true]) === [] ? null : $change;
    }

    /**
     * Whether the form is for a general event, which sends its own title, text, categories, who can come
     * and whether agreements are required: the course chosen is none, or, left as it would be, the event it
     * is drawn for or starts from is a general event, as the page says in {@see TYPE}. A class sends none
     * of them, since they are its course's, its description and picture among them.
     */
    public function isGeneral(): bool
    {
        $course = $this->text('courseId');

        return $course === self::NO_COURSE || ($course === '' && $this->text(self::TYPE) !== self::CLASS_TYPE);
    }

    /**
     * Whether the form drew the event's times and location, which it carries its place as drawn beside, under
     * {@see DRAWN}: the event's page draws them for an event that is not over, and for a person who may change them.
     */
    public function timesDrawn(): bool
    {
        return is_string($this->request->input(self::DRAWN.'.place.type'));
    }

    /**
     * Whether the change form was drawn for a class, as the event was read: the course it carries as drawn,
     * under {@see DRAWN}, is one. A form that carries no drawn course was drawn for no class.
     */
    public function drawnForAClass(): bool
    {
        $drawn = $this->request->input(self::DRAWN.'.courseId');

        return is_string($drawn) && $drawn !== '' && $drawn !== self::NO_COURSE;
    }

    /**
     * The event's meetings and place, with the reason for a move, and for an event of a run which of its
     * events take them, as the form's choice sent it.
     *
     * A row that carries a meeting's id moves that meeting, so it keeps its row; a row with no id and
     * no time is an empty row the form offered, and is left out; a meeting whose row was removed is not
     * sent, so the server removes it. A time sent back as the form showed it keeps the moment it showed.
     *
     * @return SetEventMeetingsRequest|Refusal Malformed, on the field, for a time that cannot be read or a
     *                                         place not chosen; unavailable when the zone could not be read.
     */
    public function toMeetings(): SetEventMeetingsRequest|Refusal
    {
        $faults = [];
        $meetings = [];
        $type = $this->choice('place.type', EventPlaceType::class, $faults);
        $rows = $this->request->input('meetings');
        foreach (is_array($rows) ? array_values($rows) : [] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $field = 'meetings.'.$index;
            // A meeting's areas are sent for an event in areas alone (EVT-25).
            $areas = $type === EventPlaceType::Area
                ? MeetingAreaRows::read($row['areas'] ?? null, $field.'.areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): SetEventMeetingsRequestMeetingsAreas => new SetEventMeetingsRequestMeetingsAreas($areaId, $startsAt, $endsAt), $faults)
                : [];
            if ($areas instanceof ShownRefusal) {
                return self::refusal($areas);
            }
            $id = self::cell($row, 'id');
            if ($id === '' && self::cell($row, 'startsAt') === '' && self::cell($row, 'endsAt') === '') {
                continue;
            }
            $starts = $this->time->fromFieldKeeping(self::cell($row, 'startsAt'), $field.'.startsAt', self::cell($row, 'shownStartsAt'));
            $ends = $this->time->fromFieldKeeping(self::cell($row, 'endsAt'), $field.'.endsAt', self::cell($row, 'shownEndsAt'));
            foreach ([$starts, $ends] as $read) {
                if ($read instanceof ShownRefusal && $read->knownCode() === RefusalCode::Unavailable) {
                    return self::refusal($read);
                }
                if ($read instanceof ShownRefusal) {
                    $faults = [...$faults, ...$read->fields];
                }
            }
            if ($starts === null) {
                $faults[$field.'.startsAt'] = $id === '' ? 'Give when it starts.' : 'Give when it starts, or remove the meeting.';
            }
            if ($starts instanceof \DateTimeImmutable && ! $ends instanceof ShownRefusal) {
                $meetings[] = new SetEventMeetingsRequestMeetings($starts, $ends ?? Omitted::Field, areas: $type === EventPlaceType::Area ? $areas : Omitted::Field, id: $id === '' ? Omitted::Field : $id);
            }
        }
        if ($type === null && ! isset($faults['place.type'])) {
            $faults['place.type'] = 'Choose where it is.';
        }
        $range = $this->choice(self::RANGE, EventRange::class, $faults);
        if ($faults !== [] || $type === null) {
            return self::invalidArgument($faults);
        }
        $reason = $this->text('reason');

        return new SetEventMeetingsRequest(
            $meetings,
            new SetEventMeetingsRequestPlace($type, ...$this->getPlaceDetails($type)),
            $reason === '' ? Omitted::Field : $reason,
            $this->doubleBooking(),
            $range ?? Omitted::Field,
        );
    }

    /**
     * Which events of its run a cancel reaches, as its box's choice sent it: left out where the box drew
     * no choice, for an event of no run.
     *
     * @return EventRange|Omitted|Refusal Malformed, on the choice, for a value that is not one of the three.
     */
    public function range(): EventRange|Omitted|Refusal
    {
        $faults = [];
        $range = $this->choice(self::RANGE, EventRange::class, $faults);

        return $faults !== [] ? self::invalidArgument($faults) : ($range ?? Omitted::Field);
    }

    /**
     * The repeats to make, as a recurrence in the calendar standard's terms, from the Repeat of an event
     * form as the usual calendars draw it: one of the listed choices ({@see RepeatPreset}), each a rule
     * worked out from the first meeting, or a custom one: how often and every so many of them, for weeks
     * the weekdays pressed, the first meeting's own always among them, and for months the first
     * meeting's day of the month, its numbered weekday or the last such weekday; then when it ends,
     * never, on a day, or after a number of occurrences, this event counted. The first meeting's day is
     * read where the organization is. Asked only where a rule is chosen ({@see repeats()}).
     *
     * @param  ?\DateTimeInterface  $firstStart  The first meeting's start as the form sends it ({@see firstStart()}); null for none.
     * @return RepeatEventRequest|Refusal Malformed, on the field, for a choice not made, a number that is
     *                                    not a whole number, a day that is not a day, a rule for an event
     *                                    with no start, and a monthly choice the first meeting's day
     *                                    cannot take; everything else is the server's to judge.
     */
    public function toRepeat(?\DateTimeInterface $firstStart): RepeatEventRequest|Refusal
    {
        $faults = [];
        $preset = $this->choice(self::REPEAT, RepeatPreset::class, $faults);
        if ($preset === null && ! isset($faults[self::REPEAT])) {
            $faults[self::REPEAT] = 'Choose how often it repeats.';
        }
        $custom = $preset === RepeatPreset::Custom;
        $frequency = $custom ? $this->choice('recurrence.frequency', RecurrenceFrequency::class, $faults) : $preset?->frequency();
        if ($custom && $frequency === null && ! isset($faults['recurrence.frequency'])) {
            $faults['recurrence.frequency'] = 'Choose how often it repeats.';
        }
        $interval = $custom ? $this->whole('recurrence.interval', $faults) : 1;
        if ($interval === null && ! isset($faults['recurrence.interval'])) {
            $faults['recurrence.interval'] = 'Give how often it repeats, from 1 to 99.';
        }
        $end = $this->choice(self::REPEAT_ENDS, RepeatEnd::class, $faults);
        if ($end === null && ! isset($faults[self::REPEAT_ENDS])) {
            $faults[self::REPEAT_ENDS] = 'Choose when it ends.';
        }
        $count = $end === RepeatEnd::After ? $this->whole('recurrence.count', $faults) : null;
        if ($end === RepeatEnd::After && $count === null && ! isset($faults['recurrence.count'])) {
            $faults['recurrence.count'] = 'Give after how many occurrences it ends.';
        }
        $until = $end === RepeatEnd::On ? $this->day('recurrence.until', $faults) : null;
        if ($end === RepeatEnd::On && $until === null && ! isset($faults['recurrence.until'])) {
            $faults['recurrence.until'] = 'Give the day it ends.';
        }
        $monthly = $custom && $frequency === RecurrenceFrequency::Monthly ? $this->choice(self::MONTHLY, MonthlyRepeat::class, $faults) : null;
        if ($custom && $frequency === RecurrenceFrequency::Monthly && $monthly === null && ! isset($faults[self::MONTHLY])) {
            $faults[self::MONTHLY] = 'Choose which day of the month.';
        }
        $ticked = $custom && $frequency === RecurrenceFrequency::Weekly ? $this->values('recurrence.byDay') : [];
        if (array_diff($ticked, array_keys(EventWords::WEEKDAYS)) !== []) {
            $faults['recurrence.byDay'] = 'Choose one of the choices offered.';
        }
        if ($firstStart === null) {
            $faults[self::REPEAT] ??= self::NO_START;
        }
        if ($faults !== [] || ! $preset instanceof RepeatPreset || ! $frequency instanceof RecurrenceFrequency || $interval === null || $firstStart === null) {
            return self::invalidArgument($faults);
        }
        $start = RepeatStart::of($firstStart, $this->time->zone());
        $days = $custom ? $this->customDays($frequency, $monthly, $ticked, $start) : ['byDay' => $preset->byDay($start), 'byMonthDay' => $preset->byMonthDay($start)];
        if ($days instanceof Refusal) {
            return $days;
        }

        return new RepeatEventRequest(new RepeatEventRequestRecurrence(
            $frequency,
            $interval,
            $days['byDay'],
            $days['byMonthDay'],
            $count ?? Omitted::Field,
            $until ?? Omitted::Field,
        ), $this->doubleBooking());
    }

    /**
     * Whether the form's Repeat chose a rule: false for "Does not repeat", and for a form that draws Repeat
     * disabled, for an event of a run, and so sends none.
     */
    public function repeats(): bool
    {
        return $this->text(self::REPEAT) !== '';
    }

    /**
     * The first meeting's start as the form sends it: the earliest start typed in a row, read where the organization is; a row whose start cannot be read is passed over, since the
     * times are judged on their own fields.
     *
     * @return ?\DateTimeImmutable Null where no row gives a start.
     */
    public function firstStart(): ?\DateTimeImmutable
    {
        $first = null;
        $rows = $this->request->input('meetings');
        foreach (is_array($rows) ? array_values($rows) : [] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $starts = $this->time->fromFieldKeeping(self::cell($row, 'startsAt'), 'meetings.'.$index.'.startsAt', self::cell($row, 'shownStartsAt'));
            if ($starts instanceof \DateTimeImmutable && ($first === null || $starts < $first)) {
                $first = $starts;
            }
        }

        return $first;
    }

    /**
     * Whether the page's Save changes the event's times or its place: a row added, a meeting the form drew
     * (its id under {@see DRAWN}) whose row was removed, a time sent
     * that is not the moment the row was drawn with, a meeting's areas not as drawn (under
     * {@see MEETING_AREAS}), or a place whose type, or the one fact that type takes, is not as drawn, under {@see DRAWN}: a fact typed under another type than the one chosen is not sent,
     * so it changes nothing. Where it changes neither, the form sends no times, so a repeat added moves nothing
     * and tells nobody (docs/design.md EVT-15). A time that cannot be read counts as changed, so it is
     * judged on its field.
     */
    public function meetingsChanged(): bool
    {
        $rows = $this->request->input('meetings');
        $drawn = $this->request->input(self::DRAWN.'.'.self::MEETING_IDS);
        $sentIds = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row)) {
                $sentIds[] = self::cell($row, 'id');
            }
        }
        foreach (is_array($drawn) ? $drawn : [] as $drawnId) {
            if (is_string($drawnId) && ! in_array($drawnId, $sentIds, true)) {
                return true;
            }
        }
        foreach (is_array($rows) ? array_values($rows) : [] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = self::cell($row, 'id');
            if ($id === '' && (self::cell($row, 'startsAt') !== '' || self::cell($row, 'endsAt') !== '')) {
                return true;
            }
            if ($id === '') {
                continue;
            }
            $drawnAreas = $this->request->input(self::DRAWN.'.'.self::MEETING_AREAS.'.'.$id);
            if ($this->text('place.type') === EventPlaceType::Area->value && MeetingAreaRows::signature($row['areas'] ?? null) !== (is_string($drawnAreas) ? $drawnAreas : '')) {
                return true;
            }
            foreach (['startsAt' => 'shownStartsAt', 'endsAt' => 'shownEndsAt'] as $cell => $shownCell) {
                $shown = self::cell($row, $shownCell);
                $read = $this->time->fromFieldKeeping(self::cell($row, $cell), 'meetings.'.$index.'.'.$cell, $shown);
                $drawn = $shown === '' ? false : \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $shown);
                if (! $read instanceof \DateTimeImmutable || ! $drawn instanceof \DateTimeImmutable || $read->getTimestamp() !== $drawn->getTimestamp()) {
                    return true;
                }
            }
        }
        $detail = match ($this->text('place.type')) {
            EventPlaceType::Online->value => 'place.onlineLink',
            EventPlaceType::Elsewhere->value => 'place.words',
            default => null,
        };

        return $this->changed('place.type') || ($detail !== null && $this->changed($detail));
    }

    /**
     * Two refusals of the form's own, of the event or its times and of its repeat, as one: fields that
     * cannot be sent on both parts are shown together, and a refusal that is not of fields stands alone.
     *
     * @param  Refusal  $first  The refusal of the event, or of its times and place.
     * @param  ?Refusal  $second  The refusal of the repeat; null where it was not refused.
     */
    public static function together(Refusal $first, ?Refusal $second): Refusal
    {
        if ($second === null) {
            return $first;
        }
        if ($first->error->code !== RefusalCode::InvalidArgument->value || $second->error->code !== RefusalCode::InvalidArgument->value) {
            return $first->error->code !== RefusalCode::InvalidArgument->value ? $first : $second;
        }

        return self::invalidArgument([...$first->error->fields, ...$second->error->fields]);
    }

    /**
     * Whether prices and a seat limit fit how a person comes: where people register here, or where how
     * they come was left to the server to fill.
     *
     * @param  ?EventRegistration  $registration  How a person comes, as chosen; null for not chosen.
     */
    public static function fits(?EventRegistration $registration): bool
    {
        return $registration === null || $registration === EventRegistration::Here;
    }

    /**
     * Whether a nonmember's price fits who the event is for: an event for everyone, or one whose
     * audience was left to the server to fill.
     *
     * @param  ?EventAudience  $audience  Who it is for, as chosen; null for not chosen.
     */
    public static function nonmemberFits(?EventAudience $audience): bool
    {
        return $audience === null || $audience === EventAudience::Everyone;
    }

    /**
     * The pricing levels of a new event, whole, where any row was typed and prices fit how a person comes;
     * null where none is sent, so a new event has one level stating nothing, or the levels of the event it
     * starts from ({@see PricingLevelForm}).
     *
     * @param  ?EventRegistration  $registration  How a person comes, as chosen.
     * @param  ?EventAudience  $audience  Who it is for, as chosen.
     * @param  array<string, string>  $faults  The fields at fault, which a price that is not an amount joins.
     * @return list<PricingLevelInput>|Refusal|null Unavailable when an amount was typed and the currency could not be read.
     */
    private function createPrices(?EventRegistration $registration, ?EventAudience $audience, array &$faults): array|Refusal|null
    {
        if (! self::fits($registration) || ! PricingLevelForm::typed($this->request)) {
            return null;
        }
        $currency = $this->currency();
        if ($currency instanceof Refusal) {
            return $currency;
        }

        return PricingLevelForm::read($this->request, $currency, self::nonmemberFits($audience), $faults);
    }

    /**
     * The pricing levels to change, whole, where the rows were typed otherwise than drawn; a nonmember's
     * price only where it fits.
     *
     * @param  ?EventAudience  $audience  Who it is for, as chosen.
     * @param  array<string, string>  $faults  The fields at fault.
     * @return list<PricingLevelInput>|Refusal|Omitted Omitted where no level changed.
     */
    private function changePrices(?EventAudience $audience, array &$faults): array|Refusal|Omitted
    {
        $drawn = $this->request->input(self::DRAWN.'.'.PricingLevelForm::FIELD);
        if (! PricingLevelForm::changed($this->request, is_string($drawn) ? $drawn : null)) {
            return Omitted::Field;
        }
        $currency = $this->currency();
        if ($currency instanceof Refusal) {
            return $currency;
        }

        return PricingLevelForm::read($this->request, $currency, self::nonmemberFits($audience), $faults);
    }

    /**
     * The days a custom repeat sends: for weeks the weekdays pressed with the first meeting's own, Monday
     * first; for months the first meeting's day of the month, its numbered weekday or the last such
     * weekday, as chosen.
     *
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  ?MonthlyRepeat  $monthly  How a monthly one falls; null for another.
     * @param  list<string>  $ticked  The weekdays pressed.
     * @param  ?RepeatStart  $start  The first meeting's day; null where the rule needs none.
     * @return array{byDay: list<string>|Omitted, byMonthDay: list<int>|Omitted}|Refusal Malformed, on the
     *                                                                                   monthly choice, for one
     *                                                                                   the day cannot take.
     */
    private function customDays(RecurrenceFrequency $frequency, ?MonthlyRepeat $monthly, array $ticked, ?RepeatStart $start): array|Refusal
    {
        if ($start !== null && $frequency === RecurrenceFrequency::Weekly) {
            return ['byDay' => array_values(array_filter(array_keys(EventWords::WEEKDAYS), static fn (string $code): bool => $code === $start->weekday || in_array($code, $ticked, true))), 'byMonthDay' => Omitted::Field];
        }
        if ($start !== null && $monthly === MonthlyRepeat::Day) {
            return ['byDay' => Omitted::Field, 'byMonthDay' => [$start->day]];
        }
        if ($start !== null && ($monthly === MonthlyRepeat::Weekday || $monthly === MonthlyRepeat::Last)) {
            $weekday = $monthly === MonthlyRepeat::Last ? $start->lastWeekday() : $start->numberedWeekday();
            if ($weekday === null) {
                return self::invalidArgument([self::MONTHLY => $monthly === MonthlyRepeat::Last
                    ? 'This event is not on the last such weekday of its month. Choose another day of the month.'
                    : 'A fifth weekday repeats only as the last such weekday of the month.']);
            }

            return ['byDay' => [$weekday], 'byMonthDay' => Omitted::Field];
        }

        return ['byDay' => Omitted::Field, 'byMonthDay' => Omitted::Field];
    }

    /**
     * The first meeting of a new event, where a start was typed, with its areas for an event in areas
     * (EVT-25).
     *
     * @param  bool  $inAreas  Whether the event is in areas, whose meeting names them.
     * @param  array<string, string>  $faults  The fields at fault.
     * @return list<CreateEventRequestMeetings>|Refusal Empty where no time was typed; unavailable when the
     *                                                  zone could not be read.
     */
    private function firstMeeting(bool $inAreas, array &$faults): array|Refusal
    {
        $areas = $inAreas
            ? MeetingAreaRows::read($this->request->input('meetings.0.areas'), 'meetings.0.areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): CreateEventRequestMeetingsAreas => new CreateEventRequestMeetingsAreas($areaId, $startsAt, $endsAt), $faults)
            : [];
        if ($areas instanceof ShownRefusal) {
            return self::refusal($areas);
        }
        $starts = $this->time->fromField($this->text('meetings.0.startsAt'), 'meetings.0.startsAt');
        $ends = $this->time->fromField($this->text('meetings.0.endsAt'), 'meetings.0.endsAt');
        foreach ([$starts, $ends] as $read) {
            if ($read instanceof ShownRefusal && $read->knownCode() === RefusalCode::Unavailable) {
                return self::refusal($read);
            }
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            }
        }
        if ($starts === null && $ends instanceof \DateTimeImmutable) {
            $faults['meetings.0.startsAt'] = 'Give when it starts, or leave both empty.';
        }

        return $starts instanceof \DateTimeImmutable && ! $ends instanceof ShownRefusal
            ? [new CreateEventRequestMeetings($starts, $ends ?? Omitted::Field, $inAreas ? $areas : Omitted::Field)]
            : [];
    }

    /**
     * The place of a new event, where one was chosen.
     *
     * @param  array<string, string>  $faults  The fields at fault.
     */
    private function createPlace(array &$faults): ?CreateEventRequestPlace
    {
        $type = $this->choice('place.type', EventPlaceType::class, $faults);

        return $type === null ? null : new CreateEventRequestPlace($type, ...$this->getPlaceDetails($type));
    }

    /**
     * The one fact of a place that its type takes: the link or the words, as typed; none for an event in
     * areas, whose meetings name them.
     *
     * @param  EventPlaceType  $type  The type chosen.
     * @return array{onlineLink: string|Omitted, words: string|Omitted}
     */
    private function getPlaceDetails(EventPlaceType $type): array
    {
        return [
            'onlineLink' => $type === EventPlaceType::Online ? $this->text('place.onlineLink') : Omitted::Field,
            'words' => $type === EventPlaceType::Elsewhere ? $this->text('place.words') : Omitted::Field,
        ];
    }

    /**
     * One of a few plain choices, as a case of its list.
     *
     * @template T of \BackedEnum
     *
     * @param  string  $field  The field, in dot notation.
     * @param  class-string<T>  $cases  The list it is one of.
     * @param  array<string, string>  $faults  The fields at fault, which a choice not in the list joins.
     * @return ?T Null where nothing was chosen.
     */
    private function choice(string $field, string $cases, array &$faults): ?\BackedEnum
    {
        $typed = $this->text($field);
        if ($typed === '') {
            return null;
        }
        $case = $cases::tryFrom($typed);
        if ($case === null) {
            $faults[$field] = 'Choose one of the choices offered.';
        }

        return $case;
    }

    /**
     * A yes-or-no choice, sent as 1 or 0.
     *
     * @param  string  $field  The field.
     * @param  array<string, string>  $faults  The fields at fault.
     * @return ?bool Null where nothing was chosen.
     */
    private function yesOrNo(string $field, array &$faults): ?bool
    {
        return match ($this->text($field)) {
            '' => null,
            '1' => true,
            '0' => false,
            default => self::fault($faults, $field, 'Choose yes or no.'),
        };
    }

    /**
     * A field typed as a day, as a date field sends it, `Y-m-d`.
     *
     * @param  string  $field  The field, as the operation names it.
     * @param  array<string, string>  $faults  The fields at fault.
     * @return ?string Null where it is empty or not a day.
     */
    private function day(string $field, array &$faults): ?string
    {
        $typed = trim($this->text($field));
        if ($typed === '') {
            return null;
        }
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $typed);
        if ($read === false || $read->format('Y-m-d') !== $typed) {
            return self::fault($faults, $field, 'Give a day, or leave it empty.');
        }

        return $typed;
    }

    /**
     * A field typed as a whole number.
     *
     * @param  string  $field  The field, as the operation names it.
     * @param  array<string, string>  $faults  The fields at fault.
     * @return ?int Null where it is empty or not a whole number.
     */
    private function whole(string $field, array &$faults): ?int
    {
        $typed = trim($this->text($field));
        if ($typed === '') {
            return null;
        }
        if (preg_match('/^[0-9]{1,9}$/', $typed) !== 1) {
            return self::fault($faults, $field, 'Give a whole number, or leave it empty.');
        }

        return (int) $typed;
    }

    /**
     * The organization's currency, in which every price is typed.
     *
     * @return string|Refusal Unavailable when the API did not answer it.
     */
    private function currency(): string|Refusal
    {
        $currency = $this->time->organization()?->currency;
        if ($currency === null) {
            return self::refusal(new ShownRefusal(RefusalCode::Unavailable->value, 'Nothing was changed: the organization\'s currency could not be read, so a price cannot be read either. Try again in a minute.'));
        }

        return $currency;
    }

    /**
     * When a seat frees, as the form sends it: with the switch Use the organization's settings on, left out
     * on a new event and on a change where the event followed already, and null on a change where it stated
     * its own; with the switch off, the choice, on a new event always and on a change where the event
     * followed or the choice differs from what the page drew. With no switch drawn, as on an event started
     * from another, the choice where one is made and differs from what was drawn.
     *
     * @param  ?WaitlistMode  $chosen  The choice made; null where none was, as while the switch is on.
     * @param  bool  $create  Whether the form makes the event.
     */
    private function waitlistModeToSend(?WaitlistMode $chosen, bool $create): WaitlistMode|Omitted|null
    {
        $follows = FormInput::text($this->request, self::WAITLIST_FOLLOWS);
        $followed = $create || $this->request->input(self::DRAWN.'.'.self::WAITLIST_FOLLOWS) === '1';
        if ($follows === '1') {
            return $followed || $this->request->input(self::DRAWN.'.'.self::WAITLIST_FOLLOWS) !== '0' ? Omitted::Field : null;
        }
        if ($chosen === null) {
            return Omitted::Field;
        }

        return ($follows === '0' && $followed) || $this->changed('waitlistMode') ? $chosen : Omitted::Field;
    }

    /**
     * Whether a field was typed otherwise than the change form was drawn with. A form that carries no
     * drawn values counts every field as changed.
     *
     * @param  string  $field  The field, in dot notation.
     */
    private function changed(string $field): bool
    {
        $drawn = $this->request->input(self::DRAWN.'.'.$field);

        return ! is_string($drawn) || $drawn !== $this->text($field);
    }

    /**
     * A field sent as several values, such as boxes ticked.
     *
     * @param  string  $field  The field.
     * @return list<string>
     */
    private function values(string $field): array
    {
        $values = $this->request->input($field);

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    /**
     * Whether Book anyway was pressed, to save a double booking: left out where it was not, so a save
     * that clashes is answered as a double booking.
     */
    private function doubleBooking(): true|Omitted
    {
        return $this->text(self::DOUBLE_BOOKING) === '1' ? true : Omitted::Field;
    }

    /**
     * A text field as it was typed.
     *
     * @param  string  $field  The field, in dot notation.
     * @return string Empty when it was not sent or is not text.
     */
    private function text(string $field): string
    {
        $value = $this->request->input($field);

        return is_string($value) ? $value : '';
    }

    /**
     * One cell of a row of the meetings the page sends, as text.
     *
     * @param  array<array-key, mixed>  $row  The row as sent.
     * @param  string  $cell  The cell's name.
     */
    private static function cell(array $row, string $cell): string
    {
        $value = $row[$cell] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * Note a field at fault and read it as nothing.
     *
     * @param  array<string, string>  $faults  The fields at fault.
     * @param  string  $field  The field.
     * @param  string  $why  What is wrong, for the person.
     */
    private static function fault(array &$faults, string $field, string $why): null
    {
        $faults[$field] = $why;

        return null;
    }

    /**
     * A refusal for fields that cannot be sent, as the API answers a malformed one.
     *
     * @param  array<string, string>  $faults  The fields at fault.
     */
    private static function invalidArgument(array $faults): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOT_SENT, 'The frontend could not send a field: a choice, a number, an amount or a time it cannot read.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * A refusal made here, as the API's own refusal reads, so it is shown and logged the same way.
     *
     * @param  ShownRefusal  $shown  The refusal.
     */
    private static function refusal(ShownRefusal $shown): Refusal
    {
        return new Refusal(new RefusalError($shown->code, $shown->message, 'The frontend did not send the form: '.$shown->message, $shown->fields, null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
