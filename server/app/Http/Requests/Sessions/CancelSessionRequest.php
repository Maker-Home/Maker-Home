<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Enums\Sessions\SessionRange;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of canceling a session (docs/design.md EVT-8, EVT-15): why, and which sessions of its run.
 */
#[Describes('Why it is canceled, as people will read it on the calendar.', field: 'reason')]
#[Describes('Which sessions: thisSession, the default, for the session alone; thisAndFollowing for it and every session of its run that starts after it; allSessions for every session of its run that has not started. A session that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for a session of no run. A cancel past this session ends the run\'s recurrence there.', field: 'range')]
#[Example(['reason' => 'The instructor is ill.'])]
final class CancelSessionRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:1', 'max:'.SessionFields::REASON_MAX],
            'range' => ['sometimes', Rule::enum(SessionRange::class)],
        ];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * Which sessions; this session alone where it is left out.
     */
    public function range(): SessionRange
    {
        return SessionRange::from((string) $this->validated('range', SessionRange::ThisSession->value));
    }
}
