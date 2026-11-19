<?php

declare(strict_types=1);

namespace App\Support;

use App\ApiClient\IdentityCheck;
use App\ApiClient\IdentityDocumentType;
use App\ApiClient\Person;
use App\Support\Admin\Words;

/**
 * The words of the types of identity document an ID check looks at, in one place for every form and card
 * that names them (docs/design.md MEM-18, CERT-15), and the check that accepted a person's legal name
 * (MEM-13). A government ID is a driving license, an ID card or a passport; a proof of address is recorded
 * beside one, and never carries the legal name.
 */
final readonly class IdentityDocuments
{
    /**
     * The words of one document type, as a person reads it. A value the client does not know is shown as
     * the kit shows any other unknown value.
     *
     * @param  IdentityDocumentType|string  $type  The type, as the API answered it.
     */
    public static function words(IdentityDocumentType|string $type): string
    {
        $known = $type instanceof IdentityDocumentType ? $type : IdentityDocumentType::tryFrom($type);

        return match ($known) {
            IdentityDocumentType::DrivingLicense => 'Driving license',
            IdentityDocumentType::IdCard => 'ID card',
            IdentityDocumentType::Passport => 'Passport',
            IdentityDocumentType::ProofOfAddress => 'Proof of address',
            null => Words::of($type),
        };
    }

    /**
     * The government IDs, each with its words, by value. Proof of address is not one.
     *
     * @return array<string, string>
     */
    public static function governmentIds(): array
    {
        return self::choices([IdentityDocumentType::DrivingLicense, IdentityDocumentType::IdCard, IdentityDocumentType::Passport]);
    }

    /**
     * Every document type a check may be recorded on, each with its words, by value: the government IDs,
     * then proof of address.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return self::choices([IdentityDocumentType::DrivingLicense, IdentityDocumentType::IdCard, IdentityDocumentType::Passport, IdentityDocumentType::ProofOfAddress]);
    }

    /**
     * Whether a document type is a government ID, which may carry the legal name as it shows it.
     *
     * @param  IdentityDocumentType  $type  The type.
     */
    public static function isGovernmentId(IdentityDocumentType $type): bool
    {
        return $type !== IdentityDocumentType::ProofOfAddress;
    }

    /**
     * The check that accepted a locked legal name: the newest check of a government ID that somebody other
     * than the person made, among the checks given (newest first, as the API lists them). Null where the
     * name is not locked, or no such check is among them.
     *
     * @param  Person  $person  The person, as read.
     * @param  list<IdentityCheck>  $checks  Their checks, newest first.
     */
    public static function accepting(Person $person, array $checks): ?IdentityCheck
    {
        if ($person->legalNameLocked !== true) {
            return null;
        }
        foreach ($checks as $check) {
            $type = $check->documentType instanceof IdentityDocumentType ? $check->documentType : IdentityDocumentType::tryFrom($check->documentType);
            if ($type !== null && self::isGovernmentId($type) && $check->checkedBy?->id !== $person->id) {
                return $check;
            }
        }

        return null;
    }

    /**
     * Each type with its words, by value.
     *
     * @param  list<IdentityDocumentType>  $types  The types, in the order offered.
     * @return array<string, string>
     */
    private static function choices(array $types): array
    {
        $words = [];
        foreach ($types as $type) {
            $words[$type->value] = self::words($type);
        }

        return $words;
    }
}
