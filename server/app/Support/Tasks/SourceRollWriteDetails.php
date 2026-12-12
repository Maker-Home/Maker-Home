<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\BillingSwitch\SourceRollWriteOutcome;

/**
 * What the hourly write of the import source's roll last did for one person (docs/design.md MIG-42): what
 * came of it, what it was to make their record show, the last day paid it carried, why where it was
 * refused or left, and when. It names no address and no name.
 */
final readonly class SourceRollWriteDetails
{
    /**
     * @param  SourceRollWriteOutcome  $outcome  What came of it.
     * @param  SourceRollWanted  $wanted  What the record was to show.
     * @param  ?string  $paidThrough  The last day paid it carried, `Y-m-d`; null for a write that carries none.
     * @param  ?string  $detail  Why, where it was refused or left; null otherwise.
     * @param  \DateTimeImmutable  $at  When.
     */
    public function __construct(
        public SourceRollWriteOutcome $outcome,
        public SourceRollWanted $wanted,
        public ?string $paidThrough,
        public ?string $detail,
        public \DateTimeImmutable $at,
    ) {}
}
