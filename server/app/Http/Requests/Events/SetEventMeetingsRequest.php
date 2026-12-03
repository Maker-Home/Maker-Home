<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventRange;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\PartOf;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of giving an event its times and its place (docs/design.md EVT-8, EVT-15, EVT-25): every
 * meeting it has from now, where it is, why it moved, and which events of its run.
 */
#[Describes('Every meeting the event has from now, none overlapping another. One sent with the id of a meeting it has moves that one; one with none is new; one it has that is not sent is removed.', field: 'meetings', checkedBeyondRules: true)]
#[Describes('A meeting of the event that this one moves.', field: 'meetings.*.id')]
#[Describes('The meeting\'s start.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start. Left out, it is the start and the event\'s length.', field: 'meetings.*.endsAt')]
#[Describes(EventFields::MEETING_AREAS_WORDS, field: 'meetings.*.areas')]
#[Describes(EventFields::MEETING_AREA_ID_WORDS, field: 'meetings.*.areas.*.areaId')]
#[Describes(EventFields::MEETING_AREA_STARTS_WORDS, field: 'meetings.*.areas.*.startsAt')]
#[Describes(EventFields::MEETING_AREA_ENDS_WORDS, field: 'meetings.*.areas.*.endsAt')]
#[Describes('Where it is: in areas, which its meetings name, online with its link, or elsewhere in words, with that one fact.', field: 'place', checkedBeyondRules: true)]
#[Describes('Which of the three.', field: 'place.type')]
#[Describes('The link, for an online event, given to admins alone.', field: 'place.onlineLink')]
#[Describes('Where it is, one line, for a place elsewhere.', field: 'place.words')]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Describes('Why it moved, as people will read it on the calendar. A published event gives one.', field: 'reason')]
#[Describes('Which events: thisEvent, the default, for the event alone; thisAndFollowing for it and every event of its run that starts after it; allEvents for every event of its run that has not started. An event that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for an event of no run. With either of the other two, each other event of the range gets the same meetings moved by its own distance in days from this one, where the organization is, and the same place and reason, and where this event\'s first meeting moves the run\'s recurrence starts again from it.', field: 'range')]
#[PartOf('meetings.*.id', 'eventId')]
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
            'range' => ['sometimes', Rule::enum(EventRange::class)],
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

    /**
     * Which events; this event alone where it is left out.
     */
    public function range(): EventRange
    {
        return EventRange::from((string) $this->validated('range', EventRange::ThisEvent->value));
    }
}
