<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of canceling a registration for a session (docs/design.md EVT-7, CERT-5): why, which is kept
 * with the cancel. Left out, the cancel is kept as asked for by whoever canceled. And whether the cancel
 * goes on to cancel the registrations linked to it.
 */
#[Describes('Why it is canceled, in plain words. Left out for a person canceling their own, which is kept as canceled by them.', field: 'reason')]
#[Describes('Whether to cancel the linked registrations too: those of the same person that rest on it, and those it rests on that nothing else would (CERT-5). Without it, a cancel that would take any is refused cancelsLinked and names them, by a person or by an admin alike.', field: 'cancelLinked')]
#[InputDefault('cancelLinked', false)]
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
            'cancelLinked' => ['sometimes', 'boolean'],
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
     * Whether to cancel the linked registrations too: false where not sent.
     */
    public function cancelLinked(): bool
    {
        return (bool) $this->validated('cancelLinked', false);
    }
}
