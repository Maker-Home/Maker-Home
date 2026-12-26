<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Enums\Sessions\SessionRange;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Sessions\SessionSchedule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of moving a session (EVT-8, EVT-12, EVT-15, EVT-25): its start, its end, the areas it books and its
 * place, each where sent and at least one of them, with why it moved, which a published session gives and its
 * registrants are told, and which sessions of its run it moves.
 */
#[Describes('Its start. Left out, it stays; a move sends at least one of startsAt, endsAt, areas and place. A session that holds attendance keeps its start and its end: another is refused with attendanceTaken.', field: 'startsAt', checkedBeyondRules: true)]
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
#[Describes('Why it moved, as its registrants are told and as people will read it on the calendar. A published session gives one: one moved with none is refused with invalidArgument.', field: 'reason')]
#[Describes('Which sessions: thisSession, the default, for the session alone; thisAndFollowing for it and every session of its run that starts after it; allSessions for every session of its run that has not started. Each other session of the range is given the same start, end and areas moved by its own distance in days from this one, where the organization is, with the same place and reason; where this session\'s start moves to another day the run\'s recurrence starts again from it. A session that has started, is canceled or holds attendance is left as it is, and one refusal moves none of them. The other two are refused for a session of no run.', field: 'range')]
#[Example(['startsAt' => '2026-06-04T18:00:00-04:00', 'endsAt' => '2026-06-04T20:00:00-04:00', 'reason' => 'The shop is closed that evening.'])]
final class MoveSessionRequest extends ApiRequest
{
    /** The fields of which a move sends at least one. */
    private const array MOVED = ['startsAt', 'endsAt', 'areas', 'place'];

    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...SessionFields::timesRules(false), ...SessionFields::placeRules(false), 'reason' => ['sometimes', 'string', 'min:1', 'max:'.SessionFields::REASON_MAX], ...SessionFields::doubleBookingRules(), 'range' => ['sometimes', Rule::enum(SessionRange::class)]];
    }

    /**
     * The checks the rules cannot state: a move sends its start, its end, its areas or its place.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            ...SessionFields::after($this),
            'startsAt' => function (Validator $validator): void {
                if (array_intersect(self::MOVED, array_keys($this->json()->all())) === []) {
                    $validator->errors()->add('*', 'A move sends the start, the end, the areas or the place.');
                }
            },
        ];
    }

    /**
     * Which sessions; this session alone where it is left out.
     */
    public function range(): SessionRange
    {
        return SessionRange::from((string) $this->validated('range', SessionRange::ThisSession->value));
    }

    /**
     * Its times, place and reason, each null where not sent.
     */
    public function schedule(): SessionSchedule
    {
        return SessionFields::schedule($this, byMove: true);
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return SessionFields::allowDoubleBooking($this);
    }
}
