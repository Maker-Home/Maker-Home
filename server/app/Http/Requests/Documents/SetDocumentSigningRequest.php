<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of making a document one that must be signed, or of setting its terms (docs/design.md CNT-7,
 * AGR-1, AGR-4, MEM-6): what it is required for and how long a signature counts, both sent, since the call sets
 * the whole. Signing is turned on over the text the caller read, by the document's version tag the call takes in
 * If-Match (API-26).
 */
#[Describes('The terms on which the document must be signed, whole: both are sent.')]
#[Describes('What it is required for, each at most once; empty for nothing. `membership` holds a membership whose cover begins from tomorrow, in the organization\'s days, at pending until this is signed, and joining asks it: already given, it keeps the day it holds them from, and left out it gives that day up, so given again it holds only covers that begin after that. `events` is asked by every session, of a class or an event, at registration, at purchase and at check-in, except one held online or one whose program asks no agreements. `access` is asked by every door and tool.', field: 'requiredFor')]
#[Describes('Whole days a signature counts, from 1 to 36,525; null for signatures that never expire.', field: 'signatureLifetimeDays')]
#[Example(['requiredFor' => ['membership', 'events', 'access'], 'signatureLifetimeDays' => 365])]
final class SetDocumentSigningRequest extends ApiRequest
{
    /**
     * The terms, both required.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'requiredFor' => ['present', 'list', 'max:'.count(AgreementRequiredFor::cases())],
            'requiredFor.*' => ['string', Rule::enum(AgreementRequiredFor::class), 'distinct'],
            'signatureLifetimeDays' => ['present', 'nullable', 'integer:strict', 'min:1', AgreementFields::LIFETIME_MAX],
        ];
    }

    /**
     * What the document is required for, each once.
     *
     * @return list<AgreementRequiredFor>
     */
    public function requiredFor(): array
    {
        $given = $this->validated('requiredFor');

        return array_values(array_map(static fn (mixed $value): AgreementRequiredFor => AgreementRequiredFor::from((string) $value), is_array($given) ? $given : []));
    }

    /**
     * Whole days a signature counts; null for signatures that never expire.
     */
    public function signatureLifetimeDays(): ?int
    {
        $days = $this->validated('signatureLifetimeDays');

        return is_int($days) ? $days : null;
    }
}
