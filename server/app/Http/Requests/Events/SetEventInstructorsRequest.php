<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventRange;
use App\Http\Requests\ApiRequest;
use App\Services\Events\EventInstructors;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PersonCheckedByOperation;
use Illuminate\Validation\Rule;

/**
 * The input of setting who teaches an event (docs/design.md EVT-11, EVT-15): every person who teaches it from
 * now, each by their id, and which events of its run.
 */
#[PersonCheckedByOperation('personIds', 'A person who teaches the event already stays on its list whoever sets it; each other person must be one the caller may address, which the operation asks itself.')]
#[Describes('Every person who teaches the event from now, each once: none for nobody.', field: 'personIds')]
#[Describes('A person on record. On a class, one on its course\'s list of instructors, or named on the class already.', field: 'personIds.*')]
#[Describes('Which events: thisEvent, the default, for the event alone; thisAndFollowing for it and every event of its run that starts after it; allEvents for every event of its run that has not started. Each one\'s list is replaced by the people sent. An event that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for an event of no run.', field: 'range')]
#[Example(['personIds' => ['Kq7mZx2NvR9tLb4WpY8sHd']])]
final class SetEventInstructorsRequest extends ApiRequest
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
            'personIds' => ['present', 'list', 'max:'.EventInstructors::MOST],
            'personIds.*' => ['string', EventFields::ID_PATTERN, 'distinct'],
            'range' => ['sometimes', Rule::enum(EventRange::class)],
        ];
    }

    /**
     * Which events; this event alone where it is left out.
     */
    public function range(): EventRange
    {
        return EventRange::from((string) $this->validated('range', EventRange::ThisEvent->value));
    }

    /**
     * The public ids of the people sent, in their order.
     *
     * @return list<string>
     */
    public function personIds(): array
    {
        return array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', (array) $this->validated('personIds')));
    }
}
