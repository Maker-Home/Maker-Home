<?php

declare(strict_types=1);

namespace App\Services\Certifications;

/**
 * The search and the filters of the list of certifications (CERT-1, MEM-22, ADM-1, CNT-7), one set for the list and
 * for a certification's place in it.
 */
final readonly class CertificationListFilters
{
    /**
     * @param  list<string>  $words  Words each to be found in the name, case ignored; none for any name.
     * @param  ?bool  $requiredToEnter  Only those that are, or are not, required to enter; null for either.
     * @param  ?bool  $carriesPermissions  Only those that carry any permission, or none; null for either.
     * @param  bool  $retired  Only those deleted; false for only those not deleted.
     * @param  ?string  $documentId  Only those that carry the document of this public id; null for any (CNT-7).
     */
    public function __construct(
        public array $words = [],
        public ?bool $requiredToEnter = null,
        public ?bool $carriesPermissions = null,
        public bool $retired = false,
        public ?string $documentId = null,
    ) {}
}
