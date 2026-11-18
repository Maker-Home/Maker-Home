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
 * The input of asking for a class one teaches to be moved or canceled (docs/design.md EVT-11): which, why,
 * and for a move every meeting as it would stand, another area, or both.
 */
#[Describes('Move or cancel.', field: 'type', checkedBeyondRules: true)]
#[Describes('Why, as the admin reads it and, once the change is made, as people read it on the calendar.', field: 'reason')]
#[Describes('For a move to other times: every meeting the class would have, none overlapping another, as giving a class its meetings takes them. One sent with the id of a meeting the class has moves that one; one with none is new; one it has that is not sent would be removed. Refused for a cancel.', field: 'meetings', checkedBeyondRules: true)]
#[Describes('A meeting of the class that this one moves.', field: 'meetings.*.id')]
#[Describes('The meeting\'s start.', field: 'meetings.*.startsAt')]
#[Describes('Its end, after its start. Left out, it is the start and the class\'s length.', field: 'meetings.*.endsAt')]
#[Describes('For a move to another area: the area, not retired. Refused for a cancel.', field: 'areaId')]
#[Example(['type' => 'move', 'reason' => 'The wood shop suits this class better.', 'areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N'])]
final class RequestEventChangeRequest extends ApiRequest
{
    /** The most characters of a reason. */
    public const int REASON_MAX = 1000;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $meetings = EventFields::meetingRules(true);
        $meetings['meetings'] = ['sometimes', 'list', 'min:1', 'max:'.EventFields::MOST_MEETINGS];

        return [
            'type' => ['required', Rule::enum(EventChangeRequestType::class)],
            'reason' => ['required', 'string', 'min:1', 'max:'.self::REASON_MAX],
            ...$meetings,
            'areaId' => ['sometimes', 'string', EventFields::ID_PATTERN],
        ];
    }

    /**
     * The checks the rules cannot state: a cancel names no meetings and no area, a move names one or both,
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
                $names = $this->has('meetings') || $this->has('areaId');
                if ($type === EventChangeRequestType::Cancel->value && $names) {
                    $validator->errors()->add('type', 'A cancel names no meetings and no area.');
                }
                if ($type === EventChangeRequestType::Move->value && ! $names) {
                    $validator->errors()->add('type', 'A move names the meetings, the area, or both.');
                }
            },
        ];
    }

    /**
     * What is asked.
     */
    public function ask(): EventChangeRequestAsk
    {
        $areaId = $this->validated('areaId');

        return new EventChangeRequestAsk(
            EventChangeRequestType::from((string) $this->validated('type')),
            (string) $this->validated('reason'),
            $this->has('meetings') ? EventFields::meetings($this) : null,
            is_string($areaId) ? $areaId : null,
        );
    }
}
