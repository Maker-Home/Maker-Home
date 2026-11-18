<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use Illuminate\Validation\Validator;

/**
 * The input of giving an event its times and its place (docs/design.md EVT-8, EVT-15, EVT-25): every
 * meeting it has from now, where it is, and why it moved.
 */
#[Describes('Every meeting the event has from now, none overlapping another. One sent with the id of a meeting it has moves that one; one with none is new; one it has that is not sent is removed.', field: 'meetings', checkedBeyondRules: true)]
#[Describes('A meeting of the event that this one moves.', field: 'meetings.*.id')]
#[Describes('The meeting\'s start.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start. Left out, it is the start and the event\'s length.', field: 'meetings.*.endsAt')]
#[Describes('Where it is: an area by its id, online with its link, or elsewhere in words, with that one fact.', field: 'place', checkedBeyondRules: true)]
#[Describes('Which of the three.', field: 'place.type')]
#[Describes('The area, not retired or the one the event is held in already, for an area.', field: 'place.areaId')]
#[Describes('The link, for an online event, given to admins alone.', field: 'place.onlineLink')]
#[Describes('Where it is, one line, for a place elsewhere.', field: 'place.words')]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Describes('Why it moved, as people will read it on the calendar. A published event gives one.', field: 'reason')]
final class SetEventMeetingsRequest extends ApiRequest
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
            ...EventFields::meetingRules(true),
            ...EventFields::placeRules(true),
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.EventFields::REASON_MAX],
            ...EventFields::doubleBookingRules(),
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return EventFields::after($this);
    }

    /**
     * The meetings, place and reason sent.
     *
     * @throws \LogicException When it is read before the input was checked.
     */
    public function schedule(): EventSchedule
    {
        $place = EventFields::place($this);
        if (! $place instanceof EventPlaceInput) {
            throw new \LogicException('The place is read once the input has been checked.');
        }
        $reason = $this->validated('reason');

        return new EventSchedule(EventFields::meetings($this), $place, is_string($reason) ? $reason : null);
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return EventFields::allowDoubleBooking($this);
    }
}
