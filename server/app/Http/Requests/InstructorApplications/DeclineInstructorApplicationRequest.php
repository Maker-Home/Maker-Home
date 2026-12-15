<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorApplications;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of declining an instructor application (docs/design.md EVT-41): why, which the person is told.
 */
#[Describes('Why it is declined, as the person who applied reads it.', field: 'reason')]
#[Example(['reason' => 'We need someone who has used the machine for a year.'])]
final class DeclineInstructorApplicationRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:'.SessionFields::REASON_MAX]];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
