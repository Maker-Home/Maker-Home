<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;

/**
 * The input of changing when a person's role ends (docs/design.md PRM-6): the new end, or null for one
 * that lasts until it is ended.
 */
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
