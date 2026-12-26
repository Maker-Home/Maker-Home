<?php

declare(strict_types=1);

namespace App\Http\Requests\Tasks;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PersonCheckedByOperation;

/**
 * The input of assigning a task (QUE-2): the person it is assigned to, the caller
 * themself or another who works the task list. A person who does not work it is refused exactly as an id of
 * nobody is.
 */
#[Example(['personId' => 'Lt4wQ9zN'])]
#[Describes('The person the task is assigned to: the caller, or another person who holds one of the task list\'s roles.', field: 'personId')]
#[PersonCheckedByOperation('personId', 'A task is assigned only to a person who works its task list, which the operation asks itself; a person who does not and an id of nobody are refused alike.')]
final class SetTaskAssigneeRequest extends ApiRequest
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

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
