<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of withdrawing a violation (docs/design.md VIO-8): why, in the admins' words.
 */
#[Describes('Why it is withdrawn, in the admins\' words. The person is never given it.', field: 'reason')]
#[Example(['reason' => 'Recorded on the wrong person.'])]
final class WithdrawViolationRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:2000', 'regex:/\S/']];
    }

    /**
     * The reason, its spaces at the ends removed.
     */
    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
