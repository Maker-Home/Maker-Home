<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of granting a certification by hand (docs/design.md CERT-4): which, and the note of the
 * one-to-one check.
 */
#[Describes('The certification granted, by its id, which the caller must reach.', field: 'certificationId')]
#[Describes('What the one-to-one check covered, in the words of whoever grants it.', field: 'note')]
#[Example(['certificationId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'note' => 'Showed the guard, the riving knife and the push sticks, and made three clean rip cuts.'])]
final class GrantCertificationRequest extends ApiRequest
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
            'certificationId' => ['required', 'string', CertificationFields::ID_PATTERN],
            'note' => ['required', 'string', 'min:1', 'max:'.CertificationFields::NOTE_LENGTH],
        ];
    }

    /**
     * The certification asked for.
     */
    public function certificationId(): string
    {
        return (string) $this->validated('certificationId');
    }

    /**
     * The note.
     */
    public function note(): string
    {
        return (string) $this->validated('note');
    }
}
