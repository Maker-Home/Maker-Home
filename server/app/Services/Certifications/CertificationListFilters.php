<?php

declare(strict_types=1);

namespace App\Services\Certifications;

/**
 * The search and the filters of the list of certifications (docs/design.md CERT-1, MEM-22, ADM-1), as the
 * list and a certification's place in it both take them from their requests
 * (App\Http\Requests\Certifications\CertificationListFields).
 */
final readonly class CertificationListFilters
{
    /**
     * @param  list<string>  $words  Words each to be found in the name, case ignored; none for any name.
     * @param  ?bool  $requiredToEnter  Only those that are, or are not, required to enter; null for either.
     * @param  ?bool  $carriesPermissions  Only those that carry any permission, or none; null for either.
     * @param  bool  $retired  Only those deleted; false for only those not deleted.
     */
    public function __construct(
        public array $words = [],
        public ?bool $requiredToEnter = null,
        public ?bool $carriesPermissions = null,
        public bool $retired = false,
    ) {}
}
