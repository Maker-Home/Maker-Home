<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Certifications\CertificationFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of marking a person completed (docs/design.md EVT-10, CERT-3): where the class's course grants
 * several certifications, the ones this person earned; left out, all that it grants.
 */
#[Describes('The certifications the person earned, each one the class\'s course grants; left out for all that it grants.', field: 'certificationIds')]
#[Describes('A certification the class\'s course grants.', field: 'certificationIds.*')]
#[Example(['certificationIds' => ['Kq7mZx2NvR9tLb4WpY8sHd']])]
final class SetRegistrationCompletionRequest extends ApiRequest
{
    /** The most certifications one marking names. */
    public const int MOST = 25;

    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'certificationIds' => ['sometimes', 'list', 'max:'.self::MOST],
            'certificationIds.*' => ['string', CertificationFields::ID_PATTERN, 'distinct'],
        ];
    }

    /**
     * The public ids of the certifications named, in their order; null where the field was not sent.
     *
     * @return ?list<string>
     */
    public function certificationIds(): ?array
    {
        if (! $this->has('certificationIds')) {
            return null;
        }

        return array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', (array) $this->validated('certificationIds')));
    }
}
