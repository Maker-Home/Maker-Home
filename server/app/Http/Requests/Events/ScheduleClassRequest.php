<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Events\EventTimesInput;
use Illuminate\Validation\Validator;

/**
 * The input of an instructor's scheduling of a class of a course they teach (docs/design.md EVT-11, EVT-1,
 * EVT-25): its start, its end and the areas it books, and nothing else. What the class is comes from its course: its title,
 * text, who can come, prices and seats are never sent.
 */
#[Describes('Its start, later than now and at most a year ahead; one later is refused with invalidArgument.', field: 'startsAt')]
#[Describes('Its end, after its start and at most twelve hours after it. Left out, it is the start and the course\'s length; where the course states a length, one sent is taken only where it is the start and that length, and any other is refused with invalidArgument, as one left out where the course states none is.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes('The areas it books, in order, one or more; the first is the class\'s place on the calendar. Each is held for its part, or for the whole class, and one at a time an area is held by another event is refused with areaClash, unless allowDoubleBooking is true. Parts may overlap and need not fill the class, and an area may be named twice.', field: 'areas')]
#[Describes('The area, not retired.', field: 'areas.*.areaId')]
#[Describes(EventFields::AREA_STARTS_WORDS, field: 'areas.*.startsAt')]
#[Describes(EventFields::AREA_ENDS_WORDS, field: 'areas.*.endsAt')]
#[Describes(EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['startsAt' => '2030-05-04T18:00:00Z', 'areas' => [['areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N']]])]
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
            ...EventFields::timesRules(true),
            'areas' => ['required', 'list', 'min:1'],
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
     * Its start, its end where sent, and its areas.
     */
    public function times(): EventTimesInput
    {
        return EventFields::times($this);
    }

    /**
     * Whether a double booking is saved.
     */
    public function allowDoubleBooking(): bool
    {
        return EventFields::allowDoubleBooking($this);
    }
}
