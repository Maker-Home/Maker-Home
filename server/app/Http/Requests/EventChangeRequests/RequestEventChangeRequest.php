<?php

declare(strict_types=1);

namespace App\Http\Requests\EventChangeRequests;

use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Services\Events\ClassScheduling;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use App\Support\EventChangeRequests\EventChangeRequestAsk;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of asking for a class one teaches to be moved or canceled (docs/design.md EVT-11, EVT-25):
 * which, why, for a move every meeting as it would stand with its areas, and whether a move made at once
 * into an area held then is made all the same.
 */
#[Describes('Move or cancel.', field: 'type', checkedBeyondRules: true)]
#[Describes('Why, as the admin reads it and, once the change is made, as people read it on the calendar unless the admin who approves it gives words of their own. Needed while somebody is signed up for the class, and refused with invalidArgument where it is left out then. While nobody is, it may be left out, and the change is then made as an admin\'s own with no reason is: a cancel, and a move of a published class, still say why.', field: 'reason')]
#[Describes('For a move: every meeting the class would have, each with its areas, one to twelve, none overlapping another, as giving a class its meetings takes them. One sent with the id of a meeting the class has moves that one; one with none is new; one it has that is not sent would be removed. Each starts later than now, but one the class has sent at its own start. Needed for a move and refused for a cancel.', field: 'meetings', checkedBeyondRules: true)]
#[Describes('A meeting of the class that this one moves.', field: 'meetings.*.id')]
#[Describes('The meeting\'s start, at most a year ahead; one later is refused with invalidArgument.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start and at most twelve hours after it. Left out, it is the start and the course\'s length, worked out when the request is made and kept with it; where the course states a length, one sent is taken only where it is the start and that length, and any other is refused with invalidArgument.', field: 'meetings.*.endsAt')]
#[Describes(EventFields::MEETING_AREAS_WORDS, field: 'meetings.*.areas')]
#[Describes(EventFields::MEETING_AREA_ID_WORDS, field: 'meetings.*.areas.*.areaId')]
#[Describes(EventFields::MEETING_AREA_STARTS_WORDS, field: 'meetings.*.areas.*.startsAt')]
#[Describes(EventFields::MEETING_AREA_ENDS_WORDS, field: 'meetings.*.areas.*.endsAt')]
#[Describes('Read only where nobody is signed up for the class, so the move is made at once. '.EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['type' => 'move', 'reason' => 'The wood shop suits this class better.', 'meetings' => [['id' => 'Mt7mZx2NvR9tLb4WpY8sHd', 'startsAt' => '2030-05-04T18:00:00Z', 'areas' => [['areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N']]]]])]
#[PartOf('meetings.*.id', 'eventId')]
final class RequestEventChangeRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $meetings = EventFields::meetingRules(true);
        $meetings['meetings'] = ['sometimes', 'list', 'min:1', 'max:'.ClassScheduling::MOST_MEETINGS];

        return [
            'type' => ['required', Rule::enum(EventChangeRequestType::class)],
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.EventFields::REASON_MAX],
            ...$meetings,
            ...EventFields::doubleBookingRules(),
        ];
    }

    /**
     * The checks the rules cannot state: a cancel names no meetings, a move names every meeting,
     * and a meeting sent with its end ends after it starts.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            ...EventFields::after($this),
            'type' => function (Validator $validator): void {
                $type = $this->input('type');
                $names = $this->has('meetings');
                if ($type === EventChangeRequestType::Cancel->value && $names) {
                    $validator->errors()->add('type', 'A cancel names no meetings.');
                }
                if ($type === EventChangeRequestType::Move->value && ! $names) {
                    $validator->errors()->add('meetings', 'A move names every meeting, each with its areas.');
                }
            },
        ];
    }

    /**
     * What is asked.
     */
    public function ask(): EventChangeRequestAsk
    {
        $reason = $this->validated('reason');

        return new EventChangeRequestAsk(
            EventChangeRequestType::from((string) $this->validated('type')),
            is_string($reason) ? $reason : null,
            $this->has('meetings') ? EventFields::meetings($this) : null,
            EventFields::allowDoubleBooking($this),
        );
    }
}
