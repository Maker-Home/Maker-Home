<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\SecretInput;

/**
 * The input of signing the waiver through a signature request (docs/design.md AGR-2, AGR-6): the code's
 * secret, the agreement and the version read, and the name as typed.
 */
#[Describes('The secret the code was made with, which with its id is the credential: its id alone is none.', field: 'secret')]
#[Describes('The key of the agreement signed, the one the request asks.', field: 'agreementKey')]
#[Describes('The version read and signed, which is the current one.', field: 'versionNumber')]
#[Describes('The name of whoever signs, as they typed it.', field: 'nameAsSigned')]
#[SecretInput('secret')]
final class SignSignatureRequestAgreementRequest extends ApiRequest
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
            'secret' => ['required', 'string', 'max:'.ReadSignatureRequestRequest::SECRET_MAX_LENGTH],
            'agreementKey' => ['required', 'string', 'regex:/^[a-z][A-Za-z0-9]{0,63}$/'],
            'versionNumber' => ['required', 'integer', 'min:1'],
            'nameAsSigned' => ['required', 'string', 'min:1', 'max:'.SignPurchaseAgreementRequest::NAME_MAX_LENGTH],
        ];
    }

    /**
     * The code's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /**
     * The agreement's key.
     */
    public function agreementKey(): string
    {
        return (string) $this->validated('agreementKey');
    }

    /**
     * The version signed.
     */
    public function versionNumber(): int
    {
        return (int) $this->validated('versionNumber');
    }

    /**
     * The name as typed.
     */
    public function nameAsSigned(): string
    {
        return (string) $this->validated('nameAsSigned');
    }
}
