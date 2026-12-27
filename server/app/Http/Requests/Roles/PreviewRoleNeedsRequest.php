<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Models\Permissions\Role;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of asking who would stop were a role to need some certifications (PRM-7): the
 * certifications it would need, whole.
 */
#[Describes('The ids of the certifications the role would need, whole, as changeRole would set them. A certification deleted or never made is refused.', field: 'needsCertifications')]
#[Example(['needsCertifications' => ['Lp3sQx8R']])]
final class PreviewRoleNeedsRequest extends ApiRequest
{
    /**
     * The certifications.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'needsCertifications' => ['present', 'list', 'max:'.Role::MOST_NEEDED_CERTIFICATIONS],
            'needsCertifications.*' => ['string', 'distinct', 'regex:'.InputIdNames::ID_PATTERN],
        ];
    }

    /**
     * The ids of the certifications sent, in the order sent.
     *
     * @return list<string>
     */
    public function needsCertifications(): array
    {
        $needs = $this->validated('needsCertifications');

        return is_array($needs) ? array_values(array_filter($needs, is_string(...))) : [];
    }
}
