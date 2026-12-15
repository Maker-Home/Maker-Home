<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\SessionListings\ListingChoice;
use App\Support\Sessions\SessionAccessInput;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionTimesInput;
use Illuminate\Validation\Validator;

/**
 * The input of making a session of the program its path names (docs/design.md EVT-1, EVT-5, EVT-11, EVT-12,
 * EVT-15, EVT-26, EVT-28, EVT-29, R570, R392, R412): its own facts, a previous session to start from, its
 * place, its start, its end and the areas it books. Its name, text, categories, who can come, prices, seats
 * and picture are the program's. What is left out is filled from the previous session, else from the
 * program. An instructor of a session who schedules a session of it sends its start, its end and its areas
 * alone.
 */
#[Describes('A previous session to start from: its place, terms, how a person comes, whether it is private, its access and where it is posted fill what is left out, and its length, which an end left out takes where the program states none. Its start and end, its areas and its note are not taken.', field: 'fromSessionId')]
#[Describes('Whether it is a private use of an area: it holds its area, is seen by admins alone and is never published. Left out, it is not.', field: 'private')]
#[Describes('A word for this one session, as plain text, shown beneath its program\'s description; null or left out for none.', field: 'note')]
#[Describes('How a person comes. With none it is free: the prices of its program\'s levels are zero for it and it has no seat limit. Left out, people register here.', field: 'registration')]
#[Describes(SessionTermsFields::CANCEL_WORDS.' Left out, it is the program\'s where it states it, else the previous session\'s, else the setting\'s.', field: SessionTermsFields::CANCEL_HOURS)]
#[Describes(SessionTermsFields::CANCELLATION_FEE_WORDS.' Left out, it is the program\'s where it states it, else the previous session\'s, else the setting\'s.', field: SessionTermsFields::CANCELLATION_FEE)]
#[Describes(SessionTermsFields::CLOSES_WORDS.' Left out, it is the program\'s where it states it, else the previous session\'s, else the setting\'s.', field: SessionTermsFields::CLOSES_HOURS)]
#[Describes('How many guests one registration may bring, 0 to 8. Left out, it is the previous session\'s, or 0. Taken only by a session registered for here, with nothing to pay, no agreements asked and every age alone.', field: 'guestLimit')]
#[Describes('Where it is: in areas, which areas names, online with its link, or elsewhere in words, with that one fact. Left out, it is the previous session\'s, or none yet.', field: 'place', checkedBeyondRules: true)]
#[Describes('Which of the three.', field: 'place.type')]
#[Describes('The link, for an online session, given to admins alone.', field: 'place.onlineLink')]
#[Describes('Where it is, one line, for a place elsewhere.', field: 'place.words')]
#[Describes('Its start. An instructor who schedules a session sends one later than now and at most a year ahead; one later is refused with invalidArgument.', field: 'startsAt')]
#[Describes('Its end, after its start. Left out, it is the start and its program\'s length, else the previous session\'s length; with neither it is refused with invalidArgument. An instructor who schedules a session holds it to at most twelve hours where the program states no length, and sends none where it states one.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes(SessionFields::AREAS_WORDS, field: 'areas')]
#[Describes(SessionFields::AREA_ID_WORDS, field: 'areas.*.areaId')]
#[Describes(SessionFields::AREA_STARTS_WORDS, field: 'areas.*.startsAt')]
#[Describes(SessionFields::AREA_ENDS_WORDS, field: 'areas.*.endsAt')]
#[Describes(SessionFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['place' => ['type' => 'area'], 'startsAt' => '2030-05-04T18:00:00Z', 'endsAt' => '2030-05-04T21:00:00Z', 'areas' => [['areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N', 'startsAt' => '2030-05-04T18:00:00Z', 'endsAt' => '2030-05-04T19:00:00Z'], ['areaId' => 'Hd8sWpY4tLb9Kq7mZx2NvR']]])]
#[Describes('How its waiting list gives out a seat that frees: everyone, where each person waiting is told and whoever signs up first has it, or inTurn, where it is offered to the next in line. Null follows the organization\'s default. Left out, the session follows the organization\'s default.', field: 'waitlistMode')]
#[Describes(SessionFields::LISTING_CHOICES_WORDS.' Left out, it is the choices of the previous session, else none, and each place follows its default.', field: 'listingChoices', checkedBeyondRules: true)]
#[Describes('The place, by the id listSessionPublishers gives it.', field: 'listingChoices.*.publisherId')]
#[Describes('Whether the session is posted there.', field: 'listingChoices.*.posted')]
#[Describes(SessionAccessFields::WORDS.' Left out, a session started from a previous one takes that session\'s, and any other its program\'s.', field: 'access')]
#[Describes(SessionAccessFields::AREAS_WORDS, field: 'access.areaIds')]
#[Describes(SessionAccessFields::AREA_ID_WORDS, field: 'access.areaIds.*')]
#[Describes(SessionAccessFields::TOOLS_WORDS, field: 'access.tools', checkedBeyondRules: true)]
#[Describes(SessionAccessFields::TOOL_ID_WORDS, field: 'access.tools.*.toolId')]
#[Describes(SessionAccessFields::INSTRUCTOR_FIRST_WORDS, field: 'access.tools.*.instructorFirst')]
#[Describes(SessionAccessFields::TOOL_UNLOCK_SECONDS_WORDS, field: 'access.tools.*.unlockSeconds')]
#[Describes(SessionAccessFields::STARTS_BEFORE_WORDS, field: 'access.startsBeforeSeconds')]
#[Describes(SessionAccessFields::ENDS_AFTER_WORDS, field: 'access.endsAfterSeconds')]
#[Describes(SessionAccessFields::OUTSIDE_DOORS_WORDS, field: 'access.instructorFirstAtOutsideDoors')]
#[Describes(SessionAccessFields::UNLOCK_AREAS_WORDS, field: 'access.unlockAreas', checkedBeyondRules: true)]
#[Describes(SessionAccessFields::UNLOCK_AREA_ID_WORDS, field: 'access.unlockAreas.*.areaId')]
#[Describes(SessionAccessFields::UNLOCK_SECONDS_WORDS, field: 'access.unlockAreas.*.unlockSeconds')]
#[NamedInput(SessionAccessFields::FIELD, SessionAccessFields::SCHEMA)]
final class CreateSessionRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...SessionFields::detailRules(false),
            'fromSessionId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            ...SessionFields::placeRules(false),
            ...SessionFields::timesRules(true),
            ...SessionFields::doubleBookingRules(),
            ...SessionFields::listingChoiceRules(),
            ...SessionAccessFields::rules(true),
        ];
    }

    /** The fields an instructor who schedules a session sends, beside which every field asks the events role. */
    public const array INSTRUCTOR_FIELDS = ['startsAt', 'endsAt', 'areas', 'allowDoubleBooking'];

    /**
     * The fields sent beyond those an instructor who schedules a session sends.
     *
     * @return list<string>
     */
    public function beyondInstructorFields(): array
    {
        /** @var array<string, mixed> $body */
        $body = $this->validated();

        return array_values(array_diff(array_keys($body), self::INSTRUCTOR_FIELDS));
    }

    /**
     * Where it is posted; null where that was not sent.
     *
     * @return ?list<ListingChoice>
     */
    public function listingChoices(): ?array
    {
        return SessionFields::listingChoices($this);
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            ...SessionFields::after($this),
            SessionAccessFields::FIELD.'.tools' => SessionAccessFields::after($this, true),
            SessionAccessFields::FIELD.'.unlockAreas' => SessionAccessFields::unlockAfter($this, true),
        ];
    }

    /**
     * What its registrations open, as sent; null where it was not sent.
     */
    public function access(): ?SessionAccessInput
    {
        return SessionAccessFields::input($this, true);
    }

    /**
     * The facts sent.
     */
    public function getDetails(): SessionInput
    {
        return SessionFields::input($this);
    }

    /**
     * The previous session to start from; null for none.
     */
    public function fromSessionId(): ?string
    {
        $id = $this->validated('fromSessionId');

        return is_string($id) ? $id : null;
    }

    /**
     * The place sent; null for none.
     */
    public function place(): ?SessionPlaceInput
    {
        return SessionFields::place($this);
    }

    /**
     * Its start, its end where sent, and its areas.
     */
    public function times(): SessionTimesInput
    {
        return SessionFields::times($this);
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return SessionFields::allowDoubleBooking($this);
    }
}
