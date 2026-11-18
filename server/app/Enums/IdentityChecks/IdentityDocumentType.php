<?php

declare(strict_types=1);

namespace App\Enums\IdentityChecks;

/**
 * The type of identity document a check looked at (docs/design.md MEM-18): a government ID, or a
 * proof of address where the ID does not show a local one. Only a check of a government ID is an ID check
 * ({@see self::isGovernmentId()}): a proof of address is recorded beside it, and is never, by itself, what a
 * certification asks (CERT-15).
 */
enum IdentityDocumentType: string
{
    /** A driver license. */
    case DrivingLicense = 'drivingLicense';

    /** A government ID card that is not a driver license. */
    case IdCard = 'idCard';

    /** A passport. */
    case Passport = 'passport';

    /** A document that shows the person's local address, where their ID does not. */
    case ProofOfAddress = 'proofOfAddress';

    /**
     * Whether the document is a government ID, and so a check of it is the ID check a certification asks
     * (MEM-18, CERT-15): a driver license, an ID card or a passport, and never a proof of address.
     */
    public function isGovernmentId(): bool
    {
        return match ($this) {
            self::DrivingLicense, self::IdCard, self::Passport => true,
            self::ProofOfAddress => false,
        };
    }

    /**
     * The types that are a government ID, in the catalogue's order.
     *
     * @return list<self>
     */
    public static function governmentIds(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => $type->isGovernmentId()));
    }
}
