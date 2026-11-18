<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of canceling a registration for an event (docs/design.md EVT-7, CERT-5): why, which is kept
 * with the cancel. Left out, the cancel is kept as asked for by whoever canceled. And whether a person's
 * own cancel goes on to cancel the later registrations that rest on it.
 */
#[Describes('Why it is canceled, in plain words. Left out for a person canceling their own, which is kept as canceled by them.', field: 'reason')]
#[Describes('Whether a person canceling their own also cancels the later registrations of theirs that rest on it, which need the certification its class gives. Without it, such a cancel is refused and names them. An admin\'s cancel cancels the one registration whatever it says.', field: 'cancelLater')]
#[InputDefault('cancelLater', false)]
#[Example(['reason' => 'I cannot come after all.'])]
final class CancelRegistrationRequest extends ApiRequest
{
    /** The most characters a reason has. */
    public const int REASON_MAX = 500;

    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.self::REASON_MAX],
            'cancelLater' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Why; null where none was sent.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }

    /**
     * Whether to cancel the later registrations that rest on it too: false where not sent.
     */
    public function cancelLater(): bool
    {
        return (bool) $this->validated('cancelLater', false);
    }
}
