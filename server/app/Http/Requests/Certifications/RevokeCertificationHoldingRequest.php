<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of revoking a person's certification (docs/design.md CERT-9): the reason.
 */
#[Describes('Why it is revoked, in the words of whoever revokes it.', field: 'reason')]
#[Example(['reason' => 'Ran the table saw without the guard after a warning.'])]
final class RevokeCertificationHoldingRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:1', 'max:'.CertificationFields::NOTE_LENGTH],
        ];
    }

    /**
     * The reason.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
