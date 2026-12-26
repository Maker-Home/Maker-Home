<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of signing an agreement a purchase asks (AGR-2, AGR-5): the purchase's secret,
 * the agreement and the version read, the name as typed, and for whom.
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE', 'documentId' => 'Jx4pS9mC', 'versionNumber' => 2, 'nameAsSigned' => 'Sample Q. Member', 'attendee' => 0])]
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('The id of the document that must be signed, the agreement signed: one the purchase\'s agreements name.', field: 'documentId')]
#[Describes('The version read and signed, which is the current one.', field: 'versionNumber')]
#[Describes('The name of whoever signs, as they typed it.', field: 'nameAsSigned')]
#[Describes('For whom it is signed, as the purchase\'s agreements number them: 0 for the buyer. Left out, the buyer.', field: 'attendee')]
#[InputDefault('attendee', 0)]
final class SignPurchaseAgreementRequest extends ApiRequest
{
    /** The most characters a name as signed has. */
    public const int NAME_MAX_LENGTH = 200;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
            'documentId' => ['required', 'string', AgreementFields::DOCUMENT_ID_PATTERN],
            'versionNumber' => ['required', 'integer', 'min:1'],
            'nameAsSigned' => ['required', 'string', 'min:1', 'max:'.self::NAME_MAX_LENGTH],
            'attendee' => ['sometimes', 'integer', 'min:0', 'max:24'],
        ];
    }

    /** The purchase's secret. */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /** The id of the document that must be signed. */
    public function documentId(): string
    {
        return (string) $this->validated('documentId');
    }

    /** The version signed. */
    public function versionNumber(): int
    {
        return (int) $this->validated('versionNumber');
    }

    /** The name as typed. */
    public function nameAsSigned(): string
    {
        return (string) $this->validated('nameAsSigned');
    }

    /** For whom. */
    public function attendee(): int
    {
        $value = $this->validated('attendee', InputDefault::of(self::class, 'attendee'));

        return is_int($value) ? $value : 0;
    }
}
