<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\NamedInput;

/**
 * The input of changing a person's holding of a role (PRM-5, PRM-6): the new end, or null
 * for one that lasts until it is ended, and, where it is sent, the limit the holding carries from now on.
 */
#[Example(['endsAt' => '2030-12-31T23:59:00Z'])]
#[Describes('When the role ends by itself, a moment later than now; null for no end.', field: 'endsAt', checkedBeyondRules: true)]
#[NamedInput('limit', 'roleGrantLimitInput')]
#[Describes('The one record the holding is limited to from now on: the permissions of the role that may be limited to its type are given on that record alone, and nothing else of the role. Null takes the limit away; left out, the limit the holding has is kept.', field: 'limit')]
#[Describes('The id of the record of that type.', field: 'limit.recordId')]
#[IdTypedBy('limit.recordId', 'limit.type')]
final class ChangeRoleGrantRequest extends ApiRequest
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
            'endsAt' => ['present', 'nullable', 'string', 'date_format:'.self::momentFormats()],
            ...self::limitRules(),
        ];
    }
}
