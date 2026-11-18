<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Services\Events\EventInstructors;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of setting who teaches an event (docs/design.md EVT-11): every person who teaches it from now,
 * each by their id.
 */
#[Describes('Every person who teaches the event from now, each once: none for nobody.', field: 'personIds')]
#[Describes('A person on record. On a class, one on its course\'s list of instructors, or named on the class already.', field: 'personIds.*')]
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
        ];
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
