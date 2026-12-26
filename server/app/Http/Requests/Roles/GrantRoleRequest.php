<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\NamedInput;

/**
 * The input of giving a person a role (PRM-4, PRM-5, PRM-6): the role, when it ends by
 * itself, where it is given for a time, and the one record it is limited to, where it is. Whether the
 * role exists, and whether it can be limited so, are the operation's to answer.
 */
#[Example(['roleId' => 'Lt4wQ9zN'])]
#[Describes('When the role ends by itself, where it is given for a time: a moment later than now.', field: 'endsAt', checkedBeyondRules: true)]
#[NamedInput('limit', 'roleGrantLimitInput')]
#[Describes('The one record the holding is limited to: the permissions of the role that may be limited to its type are given on that record alone, and nothing else of the role. Left out or null, the holding has no limit.', field: 'limit')]
#[Describes('The id of the record of that type.', field: 'limit.recordId')]
#[IdTypedBy('limit.recordId', 'limit.type')]
#[Describes('The role given.', field: 'roleId')]
final class GrantRoleRequest extends ApiRequest
{
    use ReadsEnd;
    use ReadsLimit;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'roleId' => ['required', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'endsAt' => ['sometimes', 'nullable', 'string', 'date_format:'.self::momentFormats()],
            ...self::limitRules(),
        ];
    }

    /**
     * The role's id, as sent.
     */
    public function roleId(): string
    {
        return (string) $this->validated('roleId');
    }
}
