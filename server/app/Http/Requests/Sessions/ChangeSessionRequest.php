<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Enums\Sessions\SessionRange;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\SessionListings\ListingChoice;
use App\Support\Sessions\SessionAccessInput;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionSchedule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of changing a session's own facts (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-28, EVT-29):
 * only the facts sent change, and a change that sends none is refused. Its name, text, who can come, prices,
 * seats and picture are its program's, and are changed there. What its registrations open (EVT-34, EVT-39)
 * is one of them, sent whole in the one shape a program's is. Its start, its end, its areas and its place
 * change here too, each where sent, the reason told to its registrants beside them. Which sessions of its run
 * it changes is a choice beside the facts, and no fact.
 */
#[MinimumFields(1)]
#[Describes('Only the facts sent are changed.')]
#[Describes('The program it is a session of. It changes only while the session is not published and not over, or it is refused with programFixed. A session of a class given a program while someone named on it is not on that program\'s list of instructors is refused with notProgramInstructor.', field: 'programId')]
#[Describes('Whether it is a private use of an area. A published session is never made private: that is refused with privateNotPublished.', field: 'private')]
#[Describes('A word for this one session, as plain text, shown beneath its program\'s description; null or empty takes it away.', field: 'note')]
#[Describes('How a person comes. With none the prices of its program\'s levels are zero for it and it has no seat limit.', field: 'registration')]
#[Describes(SessionTermsFields::CANCEL_WORDS, field: SessionTermsFields::CANCEL_HOURS)]
#[Describes(SessionTermsFields::CANCELLATION_FEE_WORDS, field: SessionTermsFields::CANCELLATION_FEE)]
#[Describes(SessionTermsFields::CLOSES_WORDS, field: SessionTermsFields::CLOSES_HOURS)]
#[Describes('How many guests one registration may bring, 0 to 8. Taken only by a session registered for here, with nothing to pay, no agreements asked and every age alone.', field: 'guestLimit')]
#[Describes('How its waiting list gives out a seat that frees: everyone, where each person waiting is told and whoever signs up first has it, or inTurn, where it is offered to the next in line. Null follows the organization\'s default. Left out, it stays as it is.', field: 'waitlistMode')]
#[Describes(SessionFields::LISTING_CHOICES_WORDS.' Left out, the choices stay as they are.', field: 'listingChoices', checkedBeyondRules: true)]
#[Describes('The place, by the id listSessionPublishers gives it.', field: 'listingChoices.*.publisherId')]
#[Describes(SessionAccessFields::WORDS.' Left out, it is unchanged.', field: 'access')]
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
#[Describes('Its start. Left out, it stays. A session that holds attendance keeps its start and its end: another is refused with attendanceTaken.', field: 'startsAt')]
#[Describes('Its end, after its start. Left out, it stays, or keeps the session\'s length after a start sent.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes(SessionFields::AREAS_WORDS.' Left out, they stay, each part moved as far as the start moves.', field: 'areas')]
#[Describes(SessionFields::AREA_ID_WORDS, field: 'areas.*.areaId')]
#[Describes(SessionFields::AREA_STARTS_WORDS, field: 'areas.*.startsAt')]
#[Describes(SessionFields::AREA_ENDS_WORDS, field: 'areas.*.endsAt')]
#[Describes('Where it is: in areas, which areas names, online with its link, or elsewhere in words, with that one fact. Left out, it stays.', field: 'place', checkedBeyondRules: true)]
#[Describes('Which of the three.', field: 'place.type')]
#[Describes('The link, for an online session, given to admins alone.', field: 'place.onlineLink')]
#[Describes('Where it is, one line, for a place elsewhere.', field: 'place.words')]
#[Describes(SessionFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Describes('Why it moved, as its registrants are told and as people will read it on the calendar. A published session given another start, end, area or place gives one.', field: 'reason')]
#[Describes('Which sessions: thisSession, the default, for the session alone; thisAndFollowing for it and every session of its run that starts after it; allSessions for every session of its run that has not started. Each is given the facts sent as one session is, and each other session of the range the same start, end and areas moved by its own distance in days from this one, where the organization is, with the same place and reason; where this session\'s start moves to another day the run\'s recurrence starts again from it. A session that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for a session of no run, and with listingChoices, which are set on the first session of the run. A range with no fact is refused.', field: 'range', checkedBeyondRules: true)]
#[Describes('Whether the session is posted there.', field: 'listingChoices.*.posted')]
final class ChangeSessionRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...SessionFields::detailRules(true), ...SessionFields::listingChoiceRules(), ...SessionAccessFields::rules(true), ...SessionFields::timesRules(false), ...SessionFields::placeRules(false), 'reason' => ['sometimes', 'string', 'min:1', 'max:'.SessionFields::REASON_MAX], ...SessionFields::doubleBookingRules(), 'range' => ['sometimes', Rule::enum(SessionRange::class)]];
    }

    /**
     * Which sessions; this session alone where it is left out.
     */
    public function range(): SessionRange
    {
        return SessionRange::from((string) $this->validated('range', SessionRange::ThisSession->value));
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
            'range' => function (Validator $validator): void {
                $body = $this->json()->all();
                if (array_key_exists('range', $body) && count($body) === 1) {
                    $validator->errors()->add('*', 'The change names no field.');
                }
                if (array_key_exists('listingChoices', $body) && ($body['range'] ?? SessionRange::ThisSession->value) !== SessionRange::ThisSession->value) {
                    $validator->errors()->add('listingChoices', 'Where a run is posted is set on its first event.');
                }
            },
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
     * Its times, place and reason, each null where it was not sent.
     */
    public function schedule(): SessionSchedule
    {
        return SessionFields::schedule($this);
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return SessionFields::allowDoubleBooking($this);
    }

    /**
     * The facts sent.
     */
    public function getDetails(): SessionInput
    {
        return SessionFields::input($this);
    }
}
