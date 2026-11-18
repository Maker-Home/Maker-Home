<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing the marks of a check-in (docs/design.md EVT-9): whether the person came late,
 * whether they left early, and how many of the registration's guests came, each left as it is where not
 * sent.
 */
#[Describes('Whether they came late; left as it is where not sent.', field: 'late')]
#[Describes('Whether they left before the meeting ended; left as it is where not sent.', field: 'leftEarly')]
#[Describes('How many of the guests the registration brings came with them, 0 to its guestCount; left as it is where not sent.', field: 'guestsPresent')]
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
            'guestsPresent' => ['sometimes', 'integer:strict', 'min:0', 'max:8'],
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

    /**
     * How many of the registration's guests came; null where not sent.
     */
    public function guestsPresent(): ?int
    {
        $value = $this->validated('guestsPresent');

        return $value === null ? null : (int) $value;
    }
}
