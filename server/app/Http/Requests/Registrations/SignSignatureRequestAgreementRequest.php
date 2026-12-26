<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;
use Illuminate\Validation\Rule;

/**
 * The input of signing an agreement through a signature request (AGR-2, AGR-6): the code's
 * secret, or none with the emailed link's token, the agreement and the version read, the name as typed, and
 * whose part it is (AGR-8).
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yEpK7xQ2mW9zR4', 'documentId' => 'Jx4pS9mC', 'versionNumber' => 2, 'nameAsSigned' => 'Sample Q. Member', 'signer' => 'person'])]
#[Describes('The secret the code was made with, which with its id is the credential: its id alone is none. Left out by a caller whose token the emailed link was exchanged for.', field: 'secret')]
#[Describes('The id of the document that must be signed, the agreement signed: the one the request asks.', field: 'documentId')]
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
            'documentId' => ['required', 'string', AgreementFields::DOCUMENT_ID_PATTERN],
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
     * The id of the document that must be signed.
     */
    public function documentId(): string
    {
        return (string) $this->validated('documentId');
    }

    /**
     * The version signed.
     */
    public function versionNumber(): int
    {
        return (int) $this->validated('versionNumber');
    }

    /**
     * Whose part is signed; null where none was said.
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
