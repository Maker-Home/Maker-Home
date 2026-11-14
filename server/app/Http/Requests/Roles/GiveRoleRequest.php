<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of giving a person a role (docs/design.md PRM-4, PRM-6): the role, and when it ends by
 * itself, where it is given for a time. Whether the role exists is the operation's to answer.
 */
#[Describes('When the role ends by itself, where it is given for a time: a moment later than now.', field: 'endsAt', checkedBeyondRules: true)]
final class GiveRoleRequest extends ApiRequest
{
    use ReadsEnd;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'roleId' => ['required', 'string', 'regex:/^[A-Za-z0-9]{22,64}$/'],
            'endsAt' => ['sometimes', 'nullable', 'string', 'date_format:'.self::momentFormats()],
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
