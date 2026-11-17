<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseStanding;

/**
 * What the list of cases across people is kept to (docs/design.md PAY-35): each filter is left out, as
 * empty or null, for every case.
 */
final readonly class RecoveryCaseFilter
{
    /**
     * @param  list<RecoveryCaseStanding>  $standings  Only cases that stand so now; every case where empty.
     * @param  list<InvoiceLineType>  $types  Only cases for things of these types; every type where empty.
     * @param  ?string  $from  Only cases due on this day or later, `Y-m-d`; null for no first day.
     * @param  ?string  $until  Only cases due on this day or earlier, `Y-m-d`; null for no last day.
     * @param  ?bool  $contacted  Only cases on which a personal contact was, or was not, logged; null for both.
     * @param  ?bool  $held  Only cases an admin's hold is, or is not, in force on; null for both.
     */
    public function __construct(
        public array $standings = [],
        public array $types = [],
        public ?string $from = null,
        public ?string $until = null,
        public ?bool $contacted = null,
        public ?bool $held = null,
    ) {}
}
