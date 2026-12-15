<?php

declare(strict_types=1);

namespace App\Http\Requests\TimeEntries;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of Start class (docs/design.md INS-2, EVT-9): nothing but whether a start earlier than the
 * organization's minutes before the class starts is taken. No moment is taken from the caller.
 */
#[Describes(EventFields::EARLY_WORDS, field: 'allowEarly')]
#[Example(['allowEarly' => true])]
final class StartClassRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return EventFields::earlyRules();
    }

    /**
     * Whether an early start is taken.
     */
    public function allowEarly(): bool
    {
        return EventFields::allowEarly($this);
    }
}
