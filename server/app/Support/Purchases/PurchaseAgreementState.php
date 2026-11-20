<?php

declare(strict_types=1);

namespace App\Support\Purchases;

/**
 * Where a purchase stands with one agreement it asks (docs/design.md AGR-2): the version, for whom, whether
 * it is required, whether a guardian signs it, and whether it is signed: kept with the purchase, or, for a buyer on record, current on
 * their own record.
 */
final readonly class PurchaseAgreementState
{
    /**
     * @param  string  $documentId  The id of the document that must be signed, the agreement.
     * @param  int  $versionNumber  The version asked.
     * @param  string  $title  The title of the version asked.
     * @param  int  $attendee  For whom: 0 for the buyer.
     * @param  bool  $required  Whether paying or completing waits for it.
     * @param  bool  $signed  Whether it is signed.
     * @param  bool  $guardianSigns  Whether a parent or guardian signs it, so the purchase takes no signature for it.
     */
    public function __construct(
        public string $documentId,
        public int $versionNumber,
        public string $title,
        public int $attendee,
        public bool $required,
        public bool $signed,
        public bool $guardianSigns,
    ) {}
}
