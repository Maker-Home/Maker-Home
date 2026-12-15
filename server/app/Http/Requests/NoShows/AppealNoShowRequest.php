<?php

declare(strict_types=1);

namespace App\Http\Requests\NoShows;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\SessionChangeRequests\DeclineSessionChangeRequestRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of an appeal of a no-show (docs/design.md EVT-22): why, in the person's words, which the admin
 * who decides it reads.
 */
#[Describes('Why, in the person\'s words, as the admin who decides the appeal reads it.', field: 'reason')]
#[Example(['reason' => 'My car broke down on the way, and I called ahead.'])]
final class AppealNoShowRequest extends ApiRequest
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
