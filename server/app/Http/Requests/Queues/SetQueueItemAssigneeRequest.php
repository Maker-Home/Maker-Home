<?php

declare(strict_types=1);

namespace App\Http\Requests\Queues;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\PersonCheckedByOperation;

/**
 * The input of assigning a queue item (docs/design.md QUE-2): the person it is assigned to, the caller
 * themself or another who works the queue. A person who does not work it is refused exactly as an id of
 * nobody is.
 */
#[Describes('The person the item is assigned to: the caller, or another person who holds one of the queue\'s roles.', field: 'personId')]
#[PersonCheckedByOperation('personId', 'An item is assigned only to a person who works its queue, which the operation asks itself; a person who does not and an id of nobody are refused alike.')]
final class SetQueueItemAssigneeRequest extends ApiRequest
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['personId' => ['required', 'string', self::ID_PATTERN]];
    }
}
