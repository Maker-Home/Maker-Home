<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of marking an instructor of a program active or not active for it (docs/design.md CERT-11):
 * whether they are active, left as it stands where not sent.
 */
#[Describes('Whether the person is active for the program; left as it stands where not sent.', field: 'active')]
#[Example(['active' => false])]
final class ChangeProgramInstructorRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['active' => ['sometimes', 'boolean:strict']];
    }

    /**
     * Whether they are to be active; null where not sent.
     */
    public function active(): ?bool
    {
        $value = $this->validated('active');

        return $value === null ? null : (bool) $value;
    }
}
