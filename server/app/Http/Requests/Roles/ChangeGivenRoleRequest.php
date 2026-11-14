<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of changing when a person's role ends (docs/design.md PRM-6): the new end, or null for one
 * that lasts until it is ended.
 */
#[Describes('When the role ends by itself, a moment later than now; null for no end.', field: 'endsAt', checkedBeyondRules: true)]
final class ChangeGivenRoleRequest extends ApiRequest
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
            'endsAt' => ['present', 'nullable', 'string', 'date_format:'.self::momentFormats()],
        ];
    }
}
