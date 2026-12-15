<?php

declare(strict_types=1);

namespace App\Http\Requests\TimeEntries;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of Start session (docs/design.md INS-2, EVT-9): nothing but whether a start earlier than the
 * organization's minutes before the session starts is taken. No moment is taken from the caller.
 */
#[Describes(SessionFields::EARLY_WORDS, field: 'allowEarly')]
#[Example(['allowEarly' => true])]
final class StartTimeEntryRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return SessionFields::earlyRules();
    }

    /**
     * Whether an early start is taken.
     */
    public function allowEarly(): bool
    {
        return SessionFields::allowEarly($this);
    }
}
