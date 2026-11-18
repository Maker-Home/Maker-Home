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
 * EVT-25): its meetings and its area, and nothing else. What the class is comes from its course: its title,
 * text, who can come, prices and seats are never sent.
 */
#[Describes('Its meetings, one to twelve, none overlapping another, the first starting later than now; each holds the area, and one at a time the area is held is refused with areaClash, unless allowDoubleBooking is true.', field: 'meetings', checkedBeyondRules: true)]
#[Describes('The meeting\'s start, at most a year ahead; one later is refused with malformed.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start and at most twelve hours after it. Left out, it is the start and the course\'s length; where the course states a length, one sent is taken only where it is the start and that length, and any other is refused with malformed, as one left out where the course states none is.', field: 'meetings.*.endsAt')]
#[Describes('The area it is held in, not retired.', field: 'areaId')]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['meetings' => [['startsAt' => '2030-05-04T18:00:00Z']], 'areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N'])]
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
            'areaId' => ['required', 'string', EventFields::ID_PATTERN],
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
     * The area named.
     */
    public function areaId(): string
    {
        return (string) $this->validated('areaId');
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
