<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionChangeRequests;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of declining a request to move or cancel a session (docs/design.md EVT-11): why, which the
 * instructor is told.
 */
#[Describes('Why it is declined, as the instructor who asked reads it.', field: 'reason')]
#[Example(['reason' => 'Another class holds that area then. Ask for another evening.'])]
final class DeclineSessionChangeRequestRequest extends ApiRequest
{
    /** The most characters of the words. */
    public const int REASON_MAX = 1000;

    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:'.self::REASON_MAX]];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
