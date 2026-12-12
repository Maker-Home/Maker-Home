<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Services\Events\ClassScheduling;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Events\MeetingInput;
use Illuminate\Validation\Validator;

/**
 * The input of an instructor's scheduling of a class of a course they teach (docs/design.md EVT-11, EVT-1,
 * EVT-25): its meetings, each with the areas it is held in, and nothing else. What the class is comes from its course: its title,
 * text, who can come, prices and seats are never sent.
 */
#[Describes('Its meetings, one to twelve, none overlapping another, the first starting later than now; each holds the areas it names.', field: 'meetings', checkedBeyondRules: true)]
#[Describes('The meeting\'s start, at most a year ahead; one later is refused with invalidArgument.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start and at most twelve hours after it. Left out, it is the start and the course\'s length; where the course states a length, one sent is taken only where it is the start and that length, and any other is refused with invalidArgument, as one left out where the course states none is.', field: 'meetings.*.endsAt')]
#[Describes('The areas the meeting is held in, in order, one or more; the first area of the first meeting is the class\'s place on the calendar. Each is held for its part, or for the whole meeting, and one at a time an area is held by another event is refused with areaClash, unless allowDoubleBooking is true. Parts may overlap and need not fill the meeting, and an area may be named twice.', field: 'meetings.*.areas')]
#[Describes('The area, not retired.', field: 'meetings.*.areas.*.areaId')]
#[Describes(EventFields::MEETING_AREA_STARTS_WORDS, field: 'meetings.*.areas.*.startsAt')]
#[Describes(EventFields::MEETING_AREA_ENDS_WORDS, field: 'meetings.*.areas.*.endsAt')]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['meetings' => [['startsAt' => '2030-05-04T18:00:00Z', 'areas' => [['areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N']]]]])]
final class ScheduleClassRequest extends ApiRequest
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
            ...EventFields::meetingRules(false),
            'meetings' => ['required', 'list', 'min:1', 'max:'.ClassScheduling::MOST_MEETINGS],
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
     * The meetings sent, in the order sent.
     *
     * @return list<MeetingInput>
     */
    public function meetings(): array
    {
        return EventFields::meetings($this);
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return EventFields::allowDoubleBooking($this);
    }
}
