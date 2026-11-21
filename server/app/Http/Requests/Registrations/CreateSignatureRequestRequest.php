<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Registrations\SignatureRequestDelivery;
use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a signature request for a person who waits at a class's check-in (docs/design.md AGR-6,
 * CNT-7): the one document it asks, which is the operation's to check against what the check-in waits on; how
 * it reaches them, a code shown on the instructor's card or a link sent by email; and for the link an address
 * typed in place of the one on record.
 */
#[Describes('The id of the document that must be signed that the request asks: one of the check-in\'s `toSign`. Left out, the waiver where it is among them, and otherwise the first of them.', field: 'documentId')]
#[Describes('How the request reaches the person: `code`, shown on the card for them to scan with their own phone; `email`, a link to sign sent to their address, and for a person under 18 to each parent or guardian on record as well.', field: 'delivery')]
#[Describes('The address to send the link to in place of the one on record, for this one message: it changes nothing on the person\'s record and proves nothing about the address. Left out, the link goes to the address the person\'s messages go to. Taken by `email` alone.', field: 'email')]
#[Example(['delivery' => 'email', 'email' => 'person@example.org'])]
final class CreateSignatureRequestRequest extends ApiRequest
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
            'documentId' => ['sometimes', 'string', AgreementFields::DOCUMENT_ID_PATTERN],
            'delivery' => ['required', 'string', 'in:'.SignatureRequestDelivery::Code->value.','.SignatureRequestDelivery::Email->value],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:254'],
        ];
    }

    /**
     * The id of the document the request asks; null where none was sent.
     */
    public function documentId(): ?string
    {
        $documentId = $this->validated('documentId');

        return is_string($documentId) ? $documentId : null;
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
