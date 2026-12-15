<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionChangeRequests;

use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\SessionChangeRequests\SessionChangeRequestAsk;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of asking for a session one teaches to be moved or canceled (docs/design.md EVT-11, EVT-25):
 * which, why, for a move its start, its end and its areas as they would stand, and whether a move made at
 * once into an area held then is made all the same.
 */
#[Describes('Move or cancel.', field: 'type', checkedBeyondRules: true)]
#[Describes('Why, as the admin reads it and, once the change is made, as people read it on the calendar unless the admin who approves it gives words of their own. Needed while somebody is signed up for the session, and refused with invalidArgument where it is left out then. While nobody is, it may be left out, and the change is then made as an admin\'s own with no reason is: a cancel, and a move of a published session, still say why.', field: 'reason')]
#[Describes('For a move: the start the session would have, later than now unless it is the session\'s own start, and at most a year ahead; one later is refused with invalidArgument. Needed for a move and refused for a cancel.', field: 'startsAt')]
#[Describes('Its end, after its start and at most twelve hours after it. Left out, it is the start and the program\'s length, worked out when the request is made and kept with it; where the program states a length, one sent is taken only where it is the start and that length, and any other is refused with invalidArgument. Refused for a cancel.', field: 'endsAt', checkedBeyondRules: true)]
#[Describes(SessionFields::AREAS_WORDS.' Left out of a move, the session keeps its own place and the areas it books.', field: 'areas')]
#[Describes(SessionFields::AREA_ID_WORDS, field: 'areas.*.areaId')]
#[Describes(SessionFields::AREA_STARTS_WORDS, field: 'areas.*.startsAt')]
#[Describes(SessionFields::AREA_ENDS_WORDS, field: 'areas.*.endsAt')]
#[Describes('Read only where nobody is signed up for the session, so the move is made at once. '.SessionFields::DOUBLE_BOOKING_WORDS, field: 'allowDoubleBooking')]
#[Example(['type' => 'move', 'reason' => 'The wood shop suits this class better.', 'startsAt' => '2030-05-04T18:00:00Z', 'areas' => [['areaId' => 'Ar4tLb9WpY8sHdKq7mZx2N']]])]
final class RequestSessionChangeRequest extends ApiRequest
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
            'type' => ['required', Rule::enum(SessionChangeRequestType::class)],
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.SessionFields::REASON_MAX],
            ...SessionFields::timesRules(false),
            ...SessionFields::doubleBookingRules(),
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
            ...SessionFields::after($this),
            'type' => function (Validator $validator): void {
                $type = $this->input('type');
                if ($type === SessionChangeRequestType::Cancel->value && ($this->has('startsAt') || $this->has('endsAt') || $this->has('areas'))) {
                    $validator->errors()->add('type', 'A cancel names no times.');
                }
                if ($type === SessionChangeRequestType::Move->value && ! $this->has('startsAt')) {
                    $validator->errors()->add('startsAt', 'A move names the start the class would have.');
                }
            },
        ];
    }

    /**
     * What is asked.
     */
    public function ask(): SessionChangeRequestAsk
    {
        $reason = $this->validated('reason');

        return new SessionChangeRequestAsk(
            SessionChangeRequestType::from((string) $this->validated('type')),
            is_string($reason) ? $reason : null,
            $this->has('startsAt') ? SessionFields::times($this) : null,
            SessionFields::allowDoubleBooking($this),
        );
    }
}
