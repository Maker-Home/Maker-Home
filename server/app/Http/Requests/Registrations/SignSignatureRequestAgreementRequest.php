<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\SecretInput;
use Illuminate\Validation\Rule;

/**
 * The input of signing the waiver through a signature request (docs/design.md AGR-2, AGR-6): the code's
 * secret, or none with the emailed link's token, the agreement and the version read, the name as typed, and
 * whose part it is (AGR-8).
 */
#[Describes('The secret the code was made with, which with its id is the credential: its id alone is none. Left out by a caller whose token the emailed link was exchanged for.', field: 'secret')]
#[Describes('The key of the agreement signed, the one the request asks.', field: 'agreementKey')]
#[Describes('The version read and signed, which is the current one.', field: 'versionNumber')]
#[Describes('The name of whoever signs, as they typed it.', field: 'nameAsSigned')]
#[Describes('Whose part is signed: `person`, the person the request is for, or `guardian`, a parent or guardian of a person under 18, in the name typed, matched against nobody on record. Required where the person is under 18, refused signerNeeded when left out; only `person` is taken for anyone else, and left out it is `person`. The request\'s stillToSign lists the parts still to sign.', field: 'signer')]
#[SecretInput('secret')]
final class SignSignatureRequestAgreementRequest extends ApiRequest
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
            'secret' => ['sometimes', 'string', 'min:1', 'max:'.ReadSignatureRequestRequest::SECRET_MAX_LENGTH],
            'agreementKey' => ['required', 'string', 'regex:/^[a-z][A-Za-z0-9]{0,63}$/'],
            'versionNumber' => ['required', 'integer', 'min:1'],
            'nameAsSigned' => ['required', 'string', 'min:1', 'max:'.SignPurchaseAgreementRequest::NAME_MAX_LENGTH],
            'signer' => ['sometimes', 'string', Rule::enum(AgreementSigner::class)],
        ];
    }

    /**
     * The code's secret; null where none was sent.
     */
    public function secret(): ?string
    {
        $secret = $this->validated('secret');

        return is_string($secret) ? $secret : null;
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
     * Whose part is signed; null where it was not said.
     */
    public function signer(): ?AgreementSigner
    {
        $signer = $this->validated('signer');

        return is_string($signer) ? AgreementSigner::from($signer) : null;
    }

    /**
     * The name as typed.
     */
    public function nameAsSigned(): string
    {
        return (string) $this->validated('nameAsSigned');
    }
}
