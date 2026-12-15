<?php

declare(strict_types=1);

namespace App\Http\Requests\EventChangeRequests;

use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\EventChangeRequests\EventChangeRequestAsk;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of asking for a class one teaches to be moved or canceled (docs/design.md EVT-11, EVT-25):
 * which, why, for a move its start, its end and its areas as they would stand, and whether a move made at
 * once into an area held then is made all the same.
 */
#[Describes('Move or cancel.', field: 'type', checkedBeyondRules: true)]
#[Describes('Why, as the admin reads it and, once the change is made, as people read it on the calendar unless the admin who approves it gives words of their own. Needed while somebody is signed up for the class, and refused with invalidArgument where it is left out then. While nobody is, it may be left out, and the change is then made as an admin\'s own with no reason is: a cancel, and a move of a published class, still say why.', field: 'reason')]
#[Describes('For a move: the start the class would have, later than now unless it is the class\'s own start, and at most a year ahead; one later is refused with invalidArgument. Needed for a move and refused for a cancel.', field: 'startsAt')]
#[Describes('Its end, after its start and at most twelve hours after it. Left out, it is the start and the course\'s length, worked out when the request is made and kept with it; where the course states a length, one sent is taken only where it is the start and that length, and any other is refused with invalidArgument. Refused for a cancel.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes(EventFields::AREAS_WORDS.' Left out of a move, the class keeps its own place and the areas it books.', field: 'areas')]
#[Describes(EventFields::AREA_ID_WORDS, field: 'areas.*.areaId')]
#[Describes(EventFields::AREA_STARTS_WORDS, field: 'areas.*.startsAt')]
#[Describes(EventFields::AREA_ENDS_WORDS, field: 'areas.*.endsAt')]
#[Describes('Read only where nobody is signed up for the class, so the move is made at once. '.EventFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['type' => 'move', 'reason' => 'The wood shop suits this class better.', 'startsAt' => '2030-05-04T18:00:00Z', 'areas' => [['areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N']]])]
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
        return [
            'type' => ['required', Rule::enum(EventChangeRequestType::class)],
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.EventFields::REASON_MAX],
            ...EventFields::timesRules(false),
            ...EventFields::doubleBookingRules(),
        ];
    }

    /**
     * The checks the rules cannot state: a cancel names no times, a move names its start, and an end sent
     * is after the start.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            ...EventFields::after($this),
            'type' => function (Validator $validator): void {
                $type = $this->input('type');
                if ($type === EventChangeRequestType::Cancel->value && ($this->has('startsAt') || $this->has('endsAt') || $this->has('areas'))) {
                    $validator->errors()->add('type', 'A cancel names no times.');
                }
                if ($type === EventChangeRequestType::Move->value && ! $this->has('startsAt')) {
                    $validator->errors()->add('startsAt', 'A move names the start the class would have.');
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
            $this->has('startsAt') ? EventFields::times($this) : null,
            EventFields::allowDoubleBooking($this),
        );
    }
}
