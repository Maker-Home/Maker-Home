<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing the marks of a check-in (docs/design.md EVT-9): whether the person came late, and
 * whether they left early, each left as it is where not sent.
 */
#[Describes('Whether they came late; left as it is where not sent.', field: 'late')]
#[Describes('Whether they left before the meeting ended; left as it is where not sent.', field: 'leftEarly')]
#[Example(['leftEarly' => true])]
final class ChangeEventCheckInRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'late' => ['sometimes', 'boolean'],
            'leftEarly' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Whether they came late; null where not sent.
     */
    public function late(): ?bool
    {
        $value = $this->validated('late');

        return $value === null ? null : (bool) $value;
    }

    /**
     * Whether they left early; null where not sent.
     */
    public function leftEarly(): ?bool
    {
        $value = $this->validated('leftEarly');

        return $value === null ? null : (bool) $value;
    }
}
