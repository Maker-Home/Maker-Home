<?php

declare(strict_types=1);

namespace App\Http\Requests\NoShows;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\SessionChangeRequests\DeclineSessionChangeRequestRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of an admin's decision on a block from registering or a no-show that names why
 * (docs/design.md EVT-21): declining a block, ending one early, or excusing a no-show. The words are kept
 * with the decision, in the audit trail.
 */
#[Describes('Why, in the admin\'s words, as other admins read it with the decision.', field: 'reason')]
#[Example(['reason' => 'Was in hospital that week.'])]
final class NoShowReasonRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:'.DeclineSessionChangeRequestRequest::REASON_MAX]];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
