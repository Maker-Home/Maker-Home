<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of granting a certification by hand (docs/design.md CERT-4, CERT-15): which, the note of the
 * one-to-one check, and whether to grant past the requirements the person does not meet.
 */
#[Describes('The certification granted, by its id, which the caller must reach.', field: 'certificationId')]
#[Describes('What the one-to-one check covered, in the words of whoever grants it.', field: 'note')]
#[Describes('True to grant although the person does not meet every requirement, those the certification takes from an area that marks it as required among them, after the refusal requirementsNotMet named what is missing; the grant records what was unmet. Only a caller who holds the permission to grant this certification through a role, or a key through its own permissions, sends it.', field: 'overrideUnmetRequirements')]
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
            'overrideUnmetRequirements' => ['sometimes', 'nullable', 'boolean:strict'],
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

    /**
     * Whether to grant past the requirements the person does not meet: false where it was left out, null or false.
     */
    public function overrideUnmetRequirements(): bool
    {
        return $this->validated('overrideUnmetRequirements') === true;
    }
}
