<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a document one that must be signed, or of setting its terms (docs/design.md CNT-7,
 * AGR-1, MEM-6): whether it holds memberships and how long a signature counts, both sent, since the call sets
 * the whole. Signing is turned on over the text the caller read, by the document's version tag the call takes in
 * If-Match (API-26).
 */
#[Describes('The terms on which the document must be signed, whole: both are sent.')]
#[Describes('True to hold a membership whose cover begins from tomorrow, in the organization\'s days, at pending until this is signed; false to hold none. Already true, it keeps the day it holds them from. False gives that day up, so switched on again it holds only covers that begin after that.', field: 'holdsMemberships')]
#[Describes('Whole days a signature counts, from 1 to 36,525; null for signatures that never run out.', field: 'signatureLifetimeDays')]
#[Example(['holdsMemberships' => true, 'signatureLifetimeDays' => 365])]
final class SetDocumentSigningRequest extends ApiRequest
{
    /**
     * The terms, both required.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'holdsMemberships' => ['required', 'boolean:strict'],
            'signatureLifetimeDays' => ['present', 'nullable', 'integer:strict', 'min:1', AgreementFields::LIFETIME_MAX],
        ];
    }

    /**
     * Whether the document holds memberships until it is signed.
     */
    public function holdsMemberships(): bool
    {
        return $this->validated('holdsMemberships') === true;
    }

    /**
     * Whole days a signature counts; null for signatures that never run out.
     */
    public function signatureLifetimeDays(): ?int
    {
        $days = $this->validated('signatureLifetimeDays');

        return is_int($days) ? $days : null;
    }
}
