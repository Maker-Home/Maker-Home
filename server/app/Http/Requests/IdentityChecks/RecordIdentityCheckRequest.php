<?php

declare(strict_types=1);

namespace App\Http\Requests\IdentityChecks;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\OneLine;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of recording an identity check (docs/design.md MEM-13, MEM-18): the type of document that was
 * looked at, and the legal name as the ID shows it where it differs. Who looked at it is the caller, and
 * when is now.
 */
#[Describes('The type of identity document that was looked at in person. A government ID, or proof of a local address where the ID does not show one, are each recorded as a check of their own.', field: 'documentType')]
#[Describes('The legal name as the ID shows it, where it differs from the one on record. Saving the check accepts the legal name, and only an admin who may correct names changes it afterwards. Sent only with a government ID: with a proof of address it is refused. Refused legalNameLocked where an earlier check accepted another name; the name on record is taken and changes nothing.', field: 'legalName', checkedBeyondRules: true)]
#[Example(['documentType' => 'drivingLicense'])]
final class RecordIdentityCheckRequest extends ApiRequest
{
    /**
     * The type, required, and the legal name, optional, one line of 1 to 200 characters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'documentType' => ['required', 'string', Rule::enum(IdentityDocumentType::class)],
            'legalName' => ['sometimes', 'string', 'min:1', 'max:200', OneLine::PATTERN],
        ];
    }

    /**
     * The check the rules cannot state: a legal name is sent only with a check of a government ID, since a
     * proof of address does not show the name the check accepts.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'legalName' => function (Validator $validator): void {
                if ($validator->errors()->has('legalName') || $validator->errors()->has('documentType') || ! $this->has('legalName')) {
                    return;
                }
                $type = IdentityDocumentType::tryFrom((string) $this->input('documentType'));
                if ($type !== null && ! $type->isGovernmentId()) {
                    $validator->errors()->add('legalName', 'Send the legal name with a check of a government ID.');
                }
            },
        ];
    }

    /**
     * The type of document, as sent.
     */
    public function documentType(): IdentityDocumentType
    {
        return IdentityDocumentType::from((string) $this->validated('documentType'));
    }

    /**
     * The legal name as the ID shows it, its spaces at the ends removed; null where none was sent.
     */
    public function legalName(): ?string
    {
        $name = $this->validated('legalName');

        return is_string($name) ? trim($name) : null;
    }
}
