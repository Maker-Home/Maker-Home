<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ChangeSessionRequest;
use App\ApiClient\ChangeSessionRequestAreas;
use App\ApiClient\ChangeSessionRequestPlace;
use App\ApiClient\CreateProgramRequest;
use App\ApiClient\CreateSessionRequest;
use App\ApiClient\CreateSessionRequestAreas;
use App\ApiClient\CreateSessionRequestPlace;
use App\ApiClient\MoveSessionRequest;
use App\ApiClient\MoveSessionRequestAreas;
use App\ApiClient\MoveSessionRequestPlace;
use App\ApiClient\Omitted;
use App\ApiClient\PricingLevelInput;
use App\ApiClient\ProgramAudience;
use App\ApiClient\ProgramType;
use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RepeatSessionRequest;
use App\ApiClient\RepeatSessionRequestRecurrence;
use App\ApiClient\SessionAccessInput;
use App\ApiClient\SessionPlaceType;
use App\ApiClient\SessionRange;
use App\ApiClient\SessionRegistration;
use App\ApiClient\WaitlistMode;
use App\Http\Controllers\Admin\Sessions\Listings\ListingChoices;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\Sessions\AreaRows;
use App\Support\Admin\Sessions\MonthlyRepeat;
use App\Support\Admin\Sessions\PricingLevelForm;
use App\Support\Admin\Sessions\RepeatEnd;
use App\Support\Admin\Sessions\RepeatPreset;
use App\Support\Admin\Sessions\RepeatStart;
use App\Support\Admin\Sessions\SessionWords;
use App\Support\Admin\Sessions\TermsForm;
use App\Support\Admin\Sessions\WhoCanComeForm;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The session forms' fields as the sessions operations take them (W-39, EVT-1, EVT-15, EVT-31).
 *
 * A field left empty is sent as no value at all, so the server fills it, from the session it starts from
 * where one is named; the frontend fills nothing itself. What does not fit is not sent: no price and no
 * seat limit where people just come, no nonmember's price for a session for members, and for a class none
 * of its program's facts, which the server refuses for a class, whatever the form held when script was
 * off. A time is typed as a day and a time of day where the organization is, and read into a moment in
 * UTC by the one class that knows the zone; a time the clocks skip is refused on its field there. An
 * amount is typed in whole units of the organization's currency. A number, an amount or a choice that
 * cannot be sent is answered here as the API answers a malformed field, on that field; everything else is
 * the API's to judge. The change form carries, beside each field, the value its page was drawn with; only
 * a field typed otherwise is sent, so a save from a page drawn before another change does not put that
 * change back. Where the session is posted, and its terms for registering and canceling while people
 * register here, are read by their own classes. When a seat frees stands behind its own switch Use the
 * organization's settings: on, a new session leaves it out and a change sends null where the session
 * stated its own; off, the choice is sent, on a new session always, on a change where the session followed
 * the organization's way or the choice differs from what the page drew.
 */
final readonly class SessionInput
{
    /** The field under which the change form carries the values its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The value of the field Program that makes a new program of type Event with the session (New program…). */
    public const string NEW_PROGRAM = 'new';

    /** The group of the session's own terms on the New session page, apart from a new program's, with the switch Use the program's terms. */
    public const string SESSION_TERMS = 'session';

    /**
     * Where, under the drawn values, a session's page carries whether its switch Use the program's terms was
     * drawn on (`1`) or off (`0`); the switch itself is the terms form's (EVT-1, EVT-7).
     */
    public const string TERMS_FOLLOW = 'termsFollowProgram';

    /** The switch Use the program's access, `1` or `0` after a hidden `0`, and where the drawn values carry it as drawn (EVT-34). */
    public const string ACCESS_FOLLOWS = 'accessFollowsProgram';

    /** Where, under the drawn values, a session's page carries its program's id, whose terms and access a switch turned on takes. */
    public const string PROGRAM = 'program';

    /** The field the button Book anyway sends, to save a double booking (EVT-25). */
    public const string DOUBLE_BOOKING = 'allowDoubleBooking';

    /** Where, under the drawn values, the form carries what the session's areas said as drawn (EVT-25). */
    public const string AREAS = 'areas';

    /**
     * The switch Use the organization's settings of When a seat frees, `1` or `0` after a hidden `0`: on, the
     * session follows the organization's way (EVT-31). The form of a session started from another draws none.
     */
    public const string WAITLIST_FOLLOWS = 'waitlistFollowsOrganizationSettings';

    /** The field of when a repeat ends. */
    public const string REPEAT_ENDS = 'ends';

    /** The field of how the session repeats: empty for "Does not repeat". */
    public const string REPEAT = 'repeat';

    /** The field of how a custom monthly repeat falls. */
    public const string MONTHLY = 'monthlyOn';

    /** The field of which sessions of a run a cancel or a move reaches. */
    public const string RANGE = 'range';

    /**
     * The name the Saves of the page's head send their range by, which the Save takes over the form's choice:
     * a button outside the form is sent before the form's fields, so under the choice's own name the
     * choice, sent after it, would be read in its place where script is off and every Save shows.
     */
    public const string SAVE_RANGE = 'saveRange';

    /** The times, the areas and the place where none of them is sent. */
    private const array NO_TIMES = ['startsAt' => Omitted::Field, 'endsAt' => Omitted::Field, 'areas' => Omitted::Field, 'place' => Omitted::Field, 'reason' => Omitted::Field, 'allowDoubleBooking' => Omitted::Field];

    /** Where the drawn values carry that the session was published as the page drew it, so its times go by a move. */
    public const string PUBLISHED = 'published';

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /** What a person is told of a repeat chosen for a session with no start. */
    private const string NO_START = 'You can\'t repeat a session that has no start time.';

    /**
     * @param  OrganizationTime  $time  Reads a typed time in the organization's zone, and gives its currency.
     */
    public function __construct(
        private Request $request,
        private OrganizationTime $time,
    ) {}

    /**
     * The session to make, under its program: its own facts, its times and place, how a person comes, and
     * where people register here its guests, when a seat frees and its terms. On the New session page the
     * terms stand behind the switch Use the program's terms: on, none is sent and
     * the session starts with its program's; off, the three are its own and must be typed. Its program's
     * facts are never sent: they are the program's (EVT-1).
     *
     * @param  SessionAccessInput|Omitted  $access  What its registrations open, read from the Access group where it changed.
     * @param  bool  $session  Whether its program is of type Event, whose sessions are posted by the session's defaults.
     * @return CreateSessionRequest|Refusal Malformed, on the field, for a choice, a number or a time that
     *                                      cannot be sent; unavailable when the organization's zone could not
     *                                      be read.
     */
    public function toCreate(SessionAccessInput|Omitted $access = Omitted::Field, bool $session = false): CreateSessionRequest|Refusal
    {
        $faults = [];
        // The guests, when a seat frees and the terms are drawn only where people register for the program here.
        $fits = $this->request->request->has('guestLimit') || $this->request->request->has(self::WAITLIST_FOLLOWS) || $this->request->request->has(self::SESSION_TERMS);
        $guests = $fits ? $this->whole('guestLimit', $faults) : null;
        $waitlistMode = $fits ? $this->choice('waitlistMode', WaitlistMode::class, $faults) : null;
        $terms = $fits ? $this->sessionTerms($faults) : [];
        $place = $this->createPlace($faults);
        $times = $this->createTimes($place?->type === SessionPlaceType::Area, $faults);
        if ($times instanceof Refusal) {
            return $times;
        }
        $private = $this->yesOrNo('private', $faults);
        if ($faults !== [] || $times === null) {
            return self::invalidArgument($faults);
        }

        return new CreateSessionRequest(
            startsAt: $times['startsAt'],
            private: $private ?? Omitted::Field,
            note: $this->text('note') === '' ? Omitted::Field : $this->text('note'),
            cancelSecondsBefore: array_key_exists(TermsForm::CANCEL, $terms) ? $terms[TermsForm::CANCEL] : Omitted::Field,
            cancellationFeePercent: array_key_exists(TermsForm::FEE, $terms) ? $terms[TermsForm::FEE] : Omitted::Field,
            registrationClosesSecondsBefore: array_key_exists(TermsForm::CLOSES, $terms) ? $terms[TermsForm::CLOSES] : Omitted::Field,
            guestLimit: $guests ?? Omitted::Field,
            waitlistMode: $fits ? $this->waitlistModeToSend($waitlistMode, true) : Omitted::Field,
            fromSessionId: $this->text('fromSessionId') === '' ? Omitted::Field : $this->text('fromSessionId'),
            place: $place ?? Omitted::Field,
            endsAt: $times['endsAt'],
            areas: $times['areas'],
            allowDoubleBooking: $this->doubleBooking(),
            listingChoices: ListingChoices::toCreate($this->request, $session),
            access: $access,
        );
    }

    /**
     * The program of the session to make, as the field Program holds it: a program's id, the value for New
     * program…, or null where none is chosen.
     */
    public function program(): ?string
    {
        $program = $this->text('programId');

        return $program === '' ? null : $program;
    }

    /**
     * Whether the session is made with a program of its own, New program… chosen, whose fields unfolded under it.
     */
    public function makesProgram(): bool
    {
        return $this->program() === self::NEW_PROGRAM;
    }

    /**
     * The program New program… makes, of type Event (EVT-1): its
     * name, description and categories, who can come, its pricing levels and seats, the terms its sessions
     * start with and the switch of pricing level, whether it keeps the materials fee, whether it asks
     * agreements, and its Store items. A field left empty is left out, so the server fills it. The
     * session's own terms are apart from these.
     *
     * @return CreateProgramRequest|Refusal Malformed, on the field, for a choice, a number or an amount that
     *                                      cannot be sent; unavailable when an amount was typed and the
     *                                      currency could not be read.
     */
    public function toCreateProgram(): CreateProgramRequest|Refusal
    {
        PricingLevelForm::keptSeatLimit($this->request);
        $faults = [];
        $whoCanCome = WhoCanComeForm::read($this->request, $faults);
        $registration = $this->choice('registration', SessionRegistration::class, $faults);
        $prices = $this->createPrices(SessionRegistration::Here, $whoCanCome?->audience, $faults);
        if ($prices instanceof Refusal) {
            return $prices;
        }
        $seats = $this->whole('seats', $faults);
        $changeAllowed = null;
        $terms = TermsForm::toSend($this->request, null, $faults, true, $changeAllowed);
        $agreements = $this->yesOrNo('agreementsAsked', $faults);
        if ($this->text('name') === '') {
            $faults['name'] = 'Enter the program\'s name.';
        }
        if ($faults !== []) {
            return self::invalidArgument($faults);
        }
        $categories = $this->values('categoryIds');

        return new CreateProgramRequest(
            name: $this->text('name'),
            type: ProgramType::Event,
            description: $this->text('description') === '' ? Omitted::Field : $this->text('description'),
            pricingLevels: $prices ?? Omitted::Field,
            seats: $seats ?? Omitted::Field,
            categoryIds: $categories === [] ? Omitted::Field : $categories,
            pricingLevelChangeSecondsBefore: $terms[TermsForm::CHANGE] ?? Omitted::Field,
            pricingLevelChangeAllowed: $changeAllowed ?? Omitted::Field,
            cancelSecondsBefore: array_key_exists(TermsForm::CANCEL, $terms) ? $terms[TermsForm::CANCEL] : Omitted::Field,
            cancellationFeePercent: array_key_exists(TermsForm::FEE, $terms) ? $terms[TermsForm::FEE] : Omitted::Field,
            registrationClosesSecondsBefore: array_key_exists(TermsForm::CLOSES, $terms) ? $terms[TermsForm::CLOSES] : Omitted::Field,
            keepsMaterialsFee: TermsForm::keepsFeeToSend($this->request, null),
            agreementsAsked: $agreements ?? Omitted::Field,
            whoCanCome: $whoCanCome ?? Omitted::Field,
            itemIds: ListedItemsChoice::toSend($this->request) ?? Omitted::Field,
            registration: $registration ?? Omitted::Field,
        );
    }

    /**
     * The session's own terms on the New session page, read from its group: none
     * where Use the program's terms is on, so the session starts with its program's; each of the three,
     * which must then be typed, where it is off.
     *
     * @param  array<string, string>  $faults  The fields at fault, by the API's name.
     * @return array<string, ?int>
     */
    private function sessionTerms(array &$faults): array
    {
        $group = $this->request->input(self::SESSION_TERMS);
        if (! is_array($group) || ($group[TermsForm::FOLLOWS] ?? '1') === '1') {
            return [];
        }
        $own = new Request([], [...$group, TermsForm::FOLLOWS => '0']);

        return TermsForm::toSend($own, null, $faults, false);
    }

    /**
     * The terms a session's page sends, behind its switch Use the program's terms: turned on, the program's
     * three as they stand now; on as drawn, none,
     * its fields being disabled; off, each typed otherwise than drawn, an emptied one as null for the
     * organization's setting.
     *
     * @param  ?array{registrationClosesHoursBefore: ?int, cancelHoursBefore: ?int, cancellationFeePercent: ?int}  $programTerms  The program's terms, the two times in seconds by the form's names, where the switch was turned on; null otherwise.
     * @param  array<string, string>  $faults  The fields at fault, by the API's name.
     * @return array<string, ?int>
     */
    private function ownTerms(?array $programTerms, array &$faults): array
    {
        if (FormInput::text($this->request, TermsForm::FOLLOWS) === '1') {
            return $programTerms ?? [];
        }
        $drawn = is_array($this->request->request->all()[self::DRAWN] ?? null) ? FormInput::group($this->request, self::DRAWN) : [];
        $own = new Request([], array_diff_key($this->request->request->all(), [TermsForm::FOLLOWS => true]));

        return TermsForm::toSend($own, $drawn, $faults, false);
    }

    /**
     * Whether a session's page's switch Use the program's terms, or Use the program's access, was turned on
     * where drawn off.
     *
     * @param  string  $switch  The switch's field.
     * @param  string  $drawnAs  Where the drawn values carry it as drawn.
     */
    public function turnedOn(string $switch, string $drawnAs): bool
    {
        return FormInput::text($this->request, $switch) === '1' && (FormInput::group($this->request, self::DRAWN)[$drawnAs] ?? null) === '0';
    }

    /**
     * The program a session's page carries among the drawn values, whose terms and access a switch turned on
     * takes; null where it carries none.
     */
    public function drawnProgram(): ?string
    {
        $program = FormInput::group($this->request, self::DRAWN)[self::PROGRAM] ?? null;

        return is_string($program) && $program !== '' ? $program : null;
    }

    /**
     * The session's facts to change: each typed otherwise than the page was drawn with, and for a session
     * of a run which of its sessions take them, as the form's choice sent it (EVT-15). Where a run is
     * posted is set on its first session alone, so it is sent only for this session. What its
     * registrations open, where given, goes with them and follows the same choice. Where the form drew its
     * times and they, its areas or its place changed, they go with them too for a session not published, with
     * a double booking allowed; a published session's go by its move ({@see toMove()}). Its program's facts are
     * never sent: they are changed on the program.
     *
     * @param  SessionAccessInput|Omitted  $access  What its registrations open, read from the Access group where it changed.
     * @param  bool  $withTimes  Whether the form's times and location are read: the page drew them open to the person.
     * @param  ?array{registrationClosesHoursBefore: ?int, cancelHoursBefore: ?int, cancellationFeePercent: ?int}  $programTerms  The program's terms, the two times in seconds by the form's names, as they stand now, where its switch Use the program's terms was turned on; null otherwise.
     * @return ChangeSessionRequest|Refusal|null Malformed, on the field, for a choice, a number, a time
     *                                           that cannot be sent or a place not chosen; unavailable when
     *                                           the zone could not be read; null when nothing was changed.
     */
    public function toChange(SessionAccessInput|Omitted $access = Omitted::Field, bool $withTimes = false, ?array $programTerms = null): ChangeSessionRequest|Refusal|null
    {
        $faults = [];
        $range = $this->choice(self::RANGE, SessionRange::class, $faults);
        $alone = $range === null || $range === SessionRange::ThisSession;
        $private = $this->yesOrNo('private', $faults);
        // The guests, when a seat frees and the terms are drawn only where people register for the program here.
        $fits = $this->request->request->has('guestLimit') || $this->request->request->has(self::WAITLIST_FOLLOWS);
        $guests = $fits ? $this->whole('guestLimit', $faults) : null;
        $waitlistMode = $fits ? $this->choice('waitlistMode', WaitlistMode::class, $faults) : null;
        $terms = $this->ownTerms($programTerms, $faults);
        $times = $withTimes && ! $this->drawnPublished() && $this->timesChanged() ? $this->changedTimes($faults, false) : self::NO_TIMES;
        if ($times instanceof Refusal) {
            return $times;
        }
        if ($faults !== []) {
            return self::invalidArgument($faults);
        }
        $change = new ChangeSessionRequest(
            private: $private !== null && $this->changed('private') ? $private : Omitted::Field,
            note: $this->changed('note') ? ($this->text('note') === '' ? null : $this->text('note')) : Omitted::Field,
            guestLimit: $guests !== null && $this->changed('guestLimit') ? $guests : Omitted::Field,
            waitlistMode: $fits ? $this->waitlistModeToSend($waitlistMode, false) : Omitted::Field,
            cancelSecondsBefore: array_key_exists(TermsForm::CANCEL, $terms) ? $terms[TermsForm::CANCEL] : Omitted::Field,
            cancellationFeePercent: array_key_exists(TermsForm::FEE, $terms) ? $terms[TermsForm::FEE] : Omitted::Field,
            registrationClosesSecondsBefore: array_key_exists(TermsForm::CLOSES, $terms) ? $terms[TermsForm::CLOSES] : Omitted::Field,
            listingChoices: $alone ? ListingChoices::toChange($this->request, false) : Omitted::Field,
            access: $access,
            startsAt: $times['startsAt'],
            endsAt: $times['endsAt'],
            areas: $times['areas'],
            place: $times['place'],
            allowDoubleBooking: $times['allowDoubleBooking'],
            range: $range ?? Omitted::Field,
        );

        // The choice of sessions alone is no change.
        return array_diff_key($change->toArray(), ['range' => true]) === [] ? null : $change;
    }

    /**
     * A published session's move: its times, its areas and its place, each where it changed from what the page
     * drew, with the reason and a double booking allowed, to the sessions of its run the form's choice sent
     * (EVT-8, EVT-15, EVT-25). Null where the form did not draw its times, the session was not published as the
     * page drew it, or nothing of them changed.
     *
     * @param  bool  $withTimes  Whether the form's times and location are read: the page drew them open to the person.
     * @return MoveSessionRequest|Refusal|null Malformed, on the field, for a choice, a time that cannot be sent or a
     *                                         place not chosen; unavailable when the zone could not be read.
     */
    public function toMove(bool $withTimes): MoveSessionRequest|Refusal|null
    {
        if (! $withTimes || ! $this->drawnPublished() || ! $this->timesChanged()) {
            return null;
        }
        $faults = [];
        $range = $this->choice(self::RANGE, SessionRange::class, $faults);
        $times = $this->changedTimes($faults, true);
        if ($times instanceof Refusal) {
            return $times;
        }
        if ($faults !== []) {
            return self::invalidArgument($faults);
        }

        $areas = $times['areas'];
        $place = $times['place'];

        return new MoveSessionRequest(
            startsAt: $times['startsAt'],
            endsAt: $times['endsAt'],
            areas: $areas instanceof Omitted ? $areas : array_map(static fn (ChangeSessionRequestAreas $area): MoveSessionRequestAreas => new MoveSessionRequestAreas($area->areaId, $area->startsAt, $area->endsAt), $areas),
            place: $place instanceof Omitted ? $place : new MoveSessionRequestPlace($place->type, $place->onlineLink, $place->words),
            reason: $times['reason'],
            allowDoubleBooking: $times['allowDoubleBooking'],
            range: $range ?? Omitted::Field,
        );
    }

    /**
     * Whether the page drew the session published, which the drawn values carry beside its place: its times and
     * location then go by a move, with its reason.
     */
    public function drawnPublished(): bool
    {
        return $this->request->input(self::DRAWN.'.'.self::PUBLISHED) === '1';
    }

    /**
     * Whether the form drew the session's times and location, which it carries its place as drawn beside, among
     * the drawn values: the session's page draws them for a session that is not over, and for a person who may
     * change them.
     */
    public function timesDrawn(): bool
    {
        return is_string($this->request->input(self::DRAWN.'.place.type'));
    }

    /**
     * The times, the areas and the place to send with the facts or by a move, each where it changed from what
     * the page drew, with the reason for a move and a double booking allowed (EVT-15, EVT-25). A start typed otherwise
     * than drawn is sent; an end typed otherwise is sent, and an end left as drawn after a start that moved,
     * or left empty, is not, so the session keeps its length. A session in areas sends its areas where they or
     * the place changed, and where they did not the server moves each part as far as the start moves. A
     * place changed is sent with the one fact its type takes. A time sent back as the form showed it keeps
     * the moment it showed.
     *
     * @param  array<string, string>  $faults  The fields at fault, which a time that cannot be read, a start left empty or a place not chosen joins.
     * @param  bool  $byMove  Whether they are sent by a move, with its reason; false for a change, which takes no reason.
     * @return array{startsAt: \DateTimeImmutable|Omitted, endsAt: \DateTimeImmutable|Omitted, areas: list<ChangeSessionRequestAreas>|Omitted, place: ChangeSessionRequestPlace|Omitted, reason: string|Omitted, allowDoubleBooking: true|Omitted}|Refusal
     *                                                                                                                                                                                                                                                     Unavailable when the zone could not be read.
     */
    private function changedTimes(array &$faults, bool $byMove): array|Refusal
    {
        $starts = $this->time->fromFieldKeeping($this->text('startsAt'), 'startsAt', $this->text('shownStartsAt'));
        $ends = $this->text('endsAt') === '' ? null : $this->time->fromFieldKeeping($this->text('endsAt'), 'endsAt', $this->text('shownEndsAt'));
        foreach ([$starts, $ends] as $read) {
            if ($read instanceof ShownRefusal && $read->knownCode() === RefusalCode::Unavailable) {
                return self::refusal($read);
            }
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            }
        }
        if ($starts === null) {
            $faults['startsAt'] = 'Give when it starts.';
        }
        $type = $this->choice('place.type', SessionPlaceType::class, $faults);
        if ($type === null && ! isset($faults['place.type'])) {
            $faults['place.type'] = 'Choose where it is.';
        }
        $placeChanged = $this->placeChanged();
        $areas = $type === SessionPlaceType::Area && ($placeChanged || $this->areasChanged())
            ? AreaRows::read($this->request->input('areas'), 'areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): ChangeSessionRequestAreas => new ChangeSessionRequestAreas($areaId, $startsAt, $endsAt), $faults)
            : Omitted::Field;
        if ($areas instanceof ShownRefusal) {
            return self::refusal($areas);
        }
        $reason = $this->text('reason');

        return [
            'startsAt' => $starts instanceof \DateTimeImmutable && $this->timeChanged('startsAt') ? $starts : Omitted::Field,
            'endsAt' => $ends instanceof \DateTimeImmutable && $this->timeChanged('endsAt') ? $ends : Omitted::Field,
            'areas' => $areas,
            'place' => $type !== null && $placeChanged ? new ChangeSessionRequestPlace($type, ...$this->getPlaceDetails($type)) : Omitted::Field,
            'reason' => $reason === '' || ! $byMove ? Omitted::Field : $reason,
            'allowDoubleBooking' => $this->doubleBooking(),
        ];
    }

    /**
     * Which sessions of its run a cancel reaches, as its box's choice sent it: left out where the box drew
     * no choice, for a session of no run.
     *
     * @return SessionRange|Omitted|Refusal Malformed, on the choice, for a value that is not one of the three.
     */
    public function range(): SessionRange|Omitted|Refusal
    {
        $faults = [];
        $range = $this->choice(self::RANGE, SessionRange::class, $faults);

        return $faults !== [] ? self::invalidArgument($faults) : ($range ?? Omitted::Field);
    }

    /**
     * The repeats to make, as a recurrence in the calendar standard's terms, from the Repeat of a session
     * form as the usual calendars draw it: one of the listed choices, each a rule
     * worked out from its start, or a custom one: how often and every so many of them, for weeks the
     * weekdays pressed, its start's own always among them, and for months its start's day of the month,
     * its numbered weekday or the last such weekday; then when it ends, never, on a day, or after a number
     * of occurrences, this session counted. Its start's day is
     * read where the organization is. Asked only where a rule is chosen.
     *
     * @param  ?\DateTimeInterface  $firstStart  Its start as the form sends it; null for none.
     * @return RepeatSessionRequest|Refusal Malformed, on the field, for a choice not made, a number that is
     *                                      not a whole number, a day that is not a day, a rule for a session
     *                                      with no start, and a monthly choice its start's day
     *                                      cannot take; everything else is the server's to judge.
     */
    public function toRepeat(?\DateTimeInterface $firstStart): RepeatSessionRequest|Refusal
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
        if (array_diff($ticked, array_keys(SessionWords::WEEKDAYS)) !== []) {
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

        return new RepeatSessionRequest(new RepeatSessionRequestRecurrence(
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
     * disabled, for a session of a run, and so sends none.
     */
    public function repeats(): bool
    {
        return $this->text(self::REPEAT) !== '';
    }

    /**
     * The session's start as the form sends it, read where the organization is; a start that cannot be read
     * counts as none, since it is judged on its own field.
     *
     * @return ?\DateTimeImmutable Null where no start is given.
     */
    public function start(): ?\DateTimeImmutable
    {
        $starts = $this->time->fromFieldKeeping($this->text('startsAt'), 'startsAt', $this->text('shownStartsAt'));

        return $starts instanceof \DateTimeImmutable ? $starts : null;
    }

    /**
     * Whether the page's Save changes the session's times, its areas or its place: a time sent that is not the
     * moment it was drawn with, its areas not as drawn, or a place whose type, or the one fact that type
     * takes, is not as drawn. Where it
     * changes none, the form sends no times, so a repeat added moves nothing and tells nobody
     * (EVT-15).
     */
    public function timesChanged(): bool
    {
        return $this->timeChanged('startsAt') || $this->timeChanged('endsAt')
            || ($this->text('place.type') === SessionPlaceType::Area->value && $this->areasChanged())
            || $this->placeChanged();
    }

    /**
     * Whether a time is sent otherwise than the moment it was drawn with, which the form carries as
     * `shownStartsAt` or `shownEndsAt`. A time that cannot be read counts as changed, so it is judged on its
     * field; an end left empty is no change, since the session keeps its length.
     *
     * @param  'startsAt'|'endsAt'  $field  The time.
     */
    private function timeChanged(string $field): bool
    {
        $typed = $this->text($field);
        if ($field === 'endsAt' && $typed === '') {
            return false;
        }
        $shown = $this->text('shown'.ucfirst($field));
        $read = $this->time->fromFieldKeeping($typed, $field, $shown);
        $drawn = $shown === '' ? false : \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $shown);

        return ! $read instanceof \DateTimeImmutable || ! $drawn instanceof \DateTimeImmutable || $read->getTimestamp() !== $drawn->getTimestamp();
    }

    /**
     * Whether the rows of the areas say otherwise than they did as drawn, which the form carries among the
     * drawn values (EVT-25).
     */
    private function areasChanged(): bool
    {
        return AreaRows::signature($this->request->input('areas')) !== $this->text(self::DRAWN.'.'.self::AREAS);
    }

    /**
     * Whether the place's type, or the one fact that type takes, is not as drawn: a fact typed under another
     * type than the one chosen is not sent, so it changes nothing.
     */
    private function placeChanged(): bool
    {
        $detail = match ($this->text('place.type')) {
            SessionPlaceType::Online->value => 'place.onlineLink',
            SessionPlaceType::Elsewhere->value => 'place.words',
            default => null,
        };

        return $this->changed('place.type') || ($detail !== null && $this->changed($detail));
    }

    /**
     * Two refusals of the form's own, of the session or its times and of its repeat, as one: fields that
     * cannot be sent on both parts are shown together, and a refusal that is not of fields stands alone.
     *
     * @param  Refusal  $first  The refusal of the session, or of its times and place.
     * @param  ?Refusal  $second  The refusal of the repeat; null where the repeat passed.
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
     * @param  ?SessionRegistration  $registration  How a person comes, as chosen; null for not chosen.
     */
    public static function fits(?SessionRegistration $registration): bool
    {
        return $registration === null || $registration === SessionRegistration::Here;
    }

    /**
     * Whether a nonmember's price fits who the session is for: a session for everyone, or one whose
     * audience was left to the server to fill.
     *
     * @param  ?ProgramAudience  $audience  Who it is for, as chosen; null for not chosen.
     */
    public static function nonmemberFits(?ProgramAudience $audience): bool
    {
        return $audience === null || $audience === ProgramAudience::Everyone;
    }

    /**
     * The pricing levels of a new session, whole, where any row was typed and prices fit how a person comes;
     * null where none is sent, so a new session has one level stating nothing, or the levels of the session it
     * starts from.
     *
     * @param  ?SessionRegistration  $registration  How a person comes, as chosen.
     * @param  ?ProgramAudience  $audience  Who it is for, as chosen.
     * @param  array<string, string>  $faults  The fields at fault, which a price that is not an amount joins.
     * @return list<PricingLevelInput>|Refusal|null Unavailable when an amount was typed and the currency could not be read.
     */
    private function createPrices(?SessionRegistration $registration, ?ProgramAudience $audience, array &$faults): array|Refusal|null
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
     * The days a custom repeat sends: for weeks the weekdays pressed with its start's own, Monday
     * first; for months its start's day of the month, its numbered weekday or the last such
     * weekday, as chosen.
     *
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  ?MonthlyRepeat  $monthly  How a monthly one falls; null for another.
     * @param  list<string>  $ticked  The weekdays pressed.
     * @param  ?RepeatStart  $start  Its start's day; null where the rule needs none.
     * @return array{byDay: list<string>|Omitted, byMonthDay: list<int>|Omitted}|Refusal Malformed, on the
     *                                                                                   monthly choice, for one
     *                                                                                   the day cannot take.
     */
    private function customDays(RecurrenceFrequency $frequency, ?MonthlyRepeat $monthly, array $ticked, ?RepeatStart $start): array|Refusal
    {
        if ($start !== null && $frequency === RecurrenceFrequency::Weekly) {
            return ['byDay' => array_values(array_filter(array_keys(SessionWords::WEEKDAYS), static fn (string $code): bool => $code === $start->weekday || in_array($code, $ticked, true))), 'byMonthDay' => Omitted::Field];
        }
        if ($start !== null && $monthly === MonthlyRepeat::Day) {
            return ['byDay' => Omitted::Field, 'byMonthDay' => [$start->day]];
        }
        if ($start !== null && ($monthly === MonthlyRepeat::Weekday || $monthly === MonthlyRepeat::Last)) {
            $weekday = $monthly === MonthlyRepeat::Last ? $start->lastWeekday() : $start->numberedWeekday();
            if ($weekday === null) {
                return self::invalidArgument([self::MONTHLY => $monthly === MonthlyRepeat::Last
                    ? 'This session is not on the last such weekday of its month. Choose another day of the month.'
                    : 'A fifth weekday repeats only as the last such weekday of the month.']);
            }

            return ['byDay' => [$weekday], 'byMonthDay' => Omitted::Field];
        }

        return ['byDay' => Omitted::Field, 'byMonthDay' => Omitted::Field];
    }

    /**
     * The start, the end and the areas of a new session, the areas for a session in areas (EVT-25). An end left
     * empty is left out, so a class takes its program's length and a duplicate its session's.
     *
     * @param  bool  $inAreas  Whether the session is in areas, which it books.
     * @param  array<string, string>  $faults  The fields at fault, which a start left empty joins.
     * @return array{startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable|Omitted, areas: list<CreateSessionRequestAreas>|Omitted}|Refusal|null
     *                                                                                                                                              Null where a time is at fault;
     *                                                                                                                                              unavailable when the zone
     *                                                                                                                                              could not be read.
     */
    private function createTimes(bool $inAreas, array &$faults): array|Refusal|null
    {
        $areas = $inAreas
            ? AreaRows::read($this->request->input('areas'), 'areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): CreateSessionRequestAreas => new CreateSessionRequestAreas($areaId, $startsAt, $endsAt), $faults)
            : [];
        if ($areas instanceof ShownRefusal) {
            return self::refusal($areas);
        }
        $starts = $this->time->fromField($this->text('startsAt'), 'startsAt');
        $ends = $this->time->fromField($this->text('endsAt'), 'endsAt');
        foreach ([$starts, $ends] as $read) {
            if ($read instanceof ShownRefusal && $read->knownCode() === RefusalCode::Unavailable) {
                return self::refusal($read);
            }
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            }
        }
        if ($starts === null) {
            $faults['startsAt'] = 'Give when it starts.';
        }

        return $starts instanceof \DateTimeImmutable && ! $ends instanceof ShownRefusal
            ? ['startsAt' => $starts, 'endsAt' => $ends ?? Omitted::Field, 'areas' => $inAreas ? $areas : Omitted::Field]
            : null;
    }

    /**
     * The place of a new session, where one was chosen.
     *
     * @param  array<string, string>  $faults  The fields at fault.
     */
    private function createPlace(array &$faults): ?CreateSessionRequestPlace
    {
        $type = $this->choice('place.type', SessionPlaceType::class, $faults);

        return $type === null ? null : new CreateSessionRequestPlace($type, ...$this->getPlaceDetails($type));
    }

    /**
     * The one fact of a place that its type takes: the link or the words, as typed; none for a session in
     * areas, which it books by name.
     *
     * @param  SessionPlaceType  $type  The type chosen.
     * @return array{onlineLink: string|Omitted, words: string|Omitted}
     */
    private function getPlaceDetails(SessionPlaceType $type): array
    {
        return [
            'onlineLink' => $type === SessionPlaceType::Online ? $this->text('place.onlineLink') : Omitted::Field,
            'words' => $type === SessionPlaceType::Elsewhere ? $this->text('place.words') : Omitted::Field,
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
     * on a new session and on a change where the session followed already, and null on a change where it stated
     * its own; with the switch off, the choice, on a new session always and on a change where the session
     * followed or the choice differs from what the page drew. With no switch drawn, as on a session started
     * from another, the choice where one is made and differs from what was drawn.
     *
     * @param  ?WaitlistMode  $chosen  The choice made; null where none was, as while the switch is on.
     * @param  bool  $create  Whether the form makes the session.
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
     * Whether Book anyway was pressed, to save a double booking: left out otherwise, so a save that clashes is
     * answered as a double booking.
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
    public static function faulted(array $faults): Refusal
    {
        return self::invalidArgument($faults);
    }

    /**
     * The form's own refusal of the fields at fault, as the API answers a malformed field.
     *
     * @param  array<string, string>  $faults  Why each field is at fault, by its name.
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
