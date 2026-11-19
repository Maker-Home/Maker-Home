<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorApplications;

use App\Http\Requests\ApiRequest;

/**
 * The input of withdrawing one's own instructor application (docs/design.md EVT-41): none, so a field sent
 * is refused.
 */
final class WithdrawInstructorApplicationRequest extends ApiRequest
{
    /**
     * No field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [];
    }
}
