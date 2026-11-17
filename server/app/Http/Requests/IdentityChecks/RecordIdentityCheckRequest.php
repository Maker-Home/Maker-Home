<?php

declare(strict_types=1);

namespace App\Http\Requests\IdentityChecks;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of recording an identity check (docs/design.md MEM-18): the type of document that was looked
 * at. Who looked at it is the caller, and when is now.
 */
#[Describes('The type of identity document that was looked at in person. A government ID, or proof of a local address where the ID does not show one, are each recorded as a check of their own.', field: 'documentType')]
#[Example(['documentType' => 'drivingLicense'])]
final class RecordIdentityCheckRequest extends ApiRequest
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
