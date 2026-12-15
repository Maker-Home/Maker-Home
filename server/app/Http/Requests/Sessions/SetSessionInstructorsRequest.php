<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Enums\Sessions\SessionRange;
use App\Http\Requests\ApiRequest;
use App\Services\Sessions\SessionInstructors;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PersonCheckedByOperation;
use Illuminate\Validation\Rule;

/**
 * The input of setting who teaches a session (docs/design.md EVT-11, EVT-15): every person who teaches it from
 * now, each by their id, and which sessions of its run.
 */
#[PersonCheckedByOperation('personIds', 'A person who teaches the event already stays on its list whoever sets it; each other person must be one the caller may address, which the operation asks itself.')]
#[Describes('Every person who teaches the session from now, each once: none for nobody.', field: 'personIds')]
#[Describes('A person on record. On a session, one on its program\'s list of instructors, or named on the session already.', field: 'personIds.*')]
#[Describes('Which sessions: thisSession, the default, for the session alone; thisAndFollowing for it and every session of its run that starts after it; allSessions for every session of its run that has not started. Each one\'s list is replaced by the people sent. A session that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for a session of no run.', field: 'range')]
#[Example(['personIds' => ['Kq7mZx2NvR9tLb4WpY8sHd']])]
final class SetSessionInstructorsRequest extends ApiRequest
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
            'personIds' => ['present', 'list', 'max:'.SessionInstructors::MOST],
            'personIds.*' => ['string', SessionFields::ID_PATTERN, 'distinct'],
            'range' => ['sometimes', Rule::enum(SessionRange::class)],
        ];
    }

    /**
     * Which sessions; this session alone where it is left out.
     */
    public function range(): SessionRange
    {
        return SessionRange::from((string) $this->validated('range', SessionRange::ThisSession->value));
    }

    /**
     * The public ids of the people sent, in their order.
     *
     * @return list<string>
     */
    public function personIds(): array
    {
        return array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', (array) $this->validated('personIds')));
    }
}
