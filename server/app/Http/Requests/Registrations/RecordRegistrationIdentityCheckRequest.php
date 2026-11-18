<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of recording, at a class's roster, that a person's ID was checked (docs/design.md CERT-15,
 * MEM-18): the type of document that was looked at. Who looked at it is the caller, and when is now.
 */
#[Describes('The type of identity document that was looked at in person. A government ID (a driver license, an ID card or a passport) is the ID check. A proof of a local address, where the ID does not show one, is recorded as a check of its own, and is never the ID check by itself.', field: 'documentType')]
#[Example(['documentType' => 'drivingLicense'])]
final class RecordRegistrationIdentityCheckRequest extends ApiRequest
{
    /**
     * The type.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'documentType' => ['required', 'string', Rule::enum(IdentityDocumentType::class)],
        ];
    }

    /**
     * The type of document, as sent.
     */
    public function documentType(): IdentityDocumentType
    {
        return IdentityDocumentType::from((string) $this->validated('documentType'));
    }
}
