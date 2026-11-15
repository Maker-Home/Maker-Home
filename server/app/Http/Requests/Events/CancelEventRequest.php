<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of canceling an event (docs/design.md EVT-8): why.
 */
#[Describes('Why it is canceled, as people will read it on the calendar.', field: 'reason')]
#[Example(['reason' => 'The instructor is ill.'])]
final class CancelEventRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:'.EventFields::REASON_MAX]];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
