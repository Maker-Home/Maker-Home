<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventRange;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of canceling an event (docs/design.md EVT-8, EVT-15): why, and which events of its run.
 */
#[Describes('Why it is canceled, as people will read it on the calendar.', field: 'reason')]
#[Describes('Which events: thisEvent, the default, for the event alone; thisAndFollowing for it and every event of its run that starts after it; allEvents for every event of its run that has not started. An event that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for an event of no run. A cancel past this event ends the run\'s recurrence there.', field: 'range')]
#[Example(['reason' => 'The instructor is ill.'])]
final class CancelEventRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:1', 'max:'.EventFields::REASON_MAX],
            'range' => ['sometimes', Rule::enum(EventRange::class)],
        ];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * Which events; this event alone where it is left out.
     */
    public function range(): EventRange
    {
        return EventRange::from((string) $this->validated('range', EventRange::ThisEvent->value));
    }
}
