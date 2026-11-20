<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Registrations\SignatureRequestDelivery;
use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of making a signature request for a person at onboarding (docs/design.md MEM-22, AGR-6): the
 * agreement to sign, how it reaches them, a code shown on the admin's screen or a link sent by email, and
 * for the link an address typed in place of the one on record. Whether the agreement exists is the
 * operation's to answer, with `unknownReference`.
 */
#[Describes('The id of the document that must be signed, the agreement the person is asked to sign.', field: 'documentId')]
#[Describes('How the request reaches the person: `code`, shown on the admin\'s screen for them to scan with their own phone; `email`, a link to sign sent to their address.', field: 'delivery')]
#[Describes('The address to send the link to in place of the one on record, for this one message: it changes nothing on the person\'s record and proves nothing about the address. Left out, the link goes to the address the person\'s messages go to. Taken by `email` alone.', field: 'email')]
#[Example(['documentId' => '3vQ8mW2pK7rT1xY5zB9nC4', 'delivery' => 'email', 'email' => 'person@example.org'])]
final class CreatePersonSignatureRequestRequest extends ApiRequest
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
            'documentId' => ['required', 'string', AgreementFields::DOCUMENT_ID_PATTERN],
            'delivery' => ['required', 'string', Rule::enum(SignatureRequestDelivery::class)],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:254'],
        ];
    }

    /**
     * The id of the document that must be signed, the agreement to sign.
     */
    public function documentId(): string
    {
        return (string) $this->validated('documentId');
    }

    /**
     * How it reaches the person.
     */
    public function delivery(): SignatureRequestDelivery
    {
        return SignatureRequestDelivery::from((string) $this->validated('delivery'));
    }

    /**
     * The address typed; null where none was.
     */
    public function email(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? trim($email) : null;
    }
}
