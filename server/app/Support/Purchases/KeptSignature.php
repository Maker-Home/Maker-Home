<?php

declare(strict_types=1);

namespace App\Support\Purchases;

/**
 * A signature kept with a purchase before its person is on record (docs/design.md AGR-2, D243): the
 * agreement and version signed, for which attendee, the name as typed and the moment it was signed. It is
 * recorded for its person when the purchase is completed, held to the version current at that moment.
 */
final readonly class KeptSignature
{
    /**
     * @param  string  $documentId  The public id of the document that must be signed.
     * @param  int  $versionNumber  The version signed.
     * @param  int  $attendee  Whom it is for: 0 for the buyer, then each other person in the type's order.
     * @param  string  $nameAsSigned  The name as typed by whoever signed.
     * @param  \DateTimeImmutable  $signedAt  The moment it was signed.
     */
    public function __construct(
        public string $documentId,
        public int $versionNumber,
        public int $attendee,
        public string $nameAsSigned,
        public \DateTimeImmutable $signedAt,
    ) {}
}
