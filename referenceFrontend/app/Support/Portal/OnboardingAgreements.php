<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\PersonAgreement;
use Illuminate\Http\Request;

/**
 * The agreement a form of onboarding is for (docs/design.md MEM-22, AGR-5, AGR-7): each step of an agreement
 * the person must sign names its document in the address of Email the link and Record paper signature
 * ({@see self::FIELD}), so the form offers that agreement and no other, and only while the person is not current
 * in it. A form drawn again after a refusal reads it from what was sent, which goes back with it.
 */
final readonly class OnboardingAgreements
{
    /** The field of the address that names the agreement's document. */
    public const string FIELD = 'documentId';

    /**
     * Of a person's agreements, the one the address names, where it is asked of them and they are not current in
     * it; empty otherwise.
     *
     * @param  list<PersonAgreement>  $agreements  Where the person stands in each agreement, as read.
     * @param  Request  $request  The request, whose address names the agreement.
     * @return list<PersonAgreement>
     */
    public static function named(array $agreements, Request $request): array
    {
        $documentId = $request->query(self::FIELD) ?? $request->old(self::FIELD);

        return is_string($documentId) && $documentId !== ''
            ? array_values(array_filter($agreements, static fn (PersonAgreement $agreement): bool => $agreement->documentId === $documentId && $agreement->asked && ! $agreement->current))
            : [];
    }
}
