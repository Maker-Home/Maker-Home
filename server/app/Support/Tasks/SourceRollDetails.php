<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\BillingSwitch\SourceRollJudgedBy;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Support\PublicId;

/**
 * What a task of the list Out of step with the source is about (docs/design.md MIG-42, QUE-2, QUE-3):
 * what the import source should show of one person a membership this system bills covers, which
 * membership, the last day the source says it is paid through, the last day it is paid for here, and
 * whose records at the source the person is judged by.
 * Computed when the task is read.
 */
final readonly class SourceRollDetails
{
    /**
     * @param  PublicId  $membershipId  The membership billed here that covers the person.
     * @param  SourceRollWanted  $wanted  What the source should show of the person.
     * @param  ?string  $sourcePaidThrough  The last day the source's record that the person is judged by says it is paid through, `Y-m-d`; null where the source gives none.
     * @param  ?string  $paidThroughHere  The last day it is paid for here, `Y-m-d`; null where none is.
     * @param  ?SourceRollJudgedBy  $judgedBy  Whose records at the source the person is judged by: their own, or their household's payer's; null where by none.
     * @param  ?SourceRollWriteDetails  $lastWrite  What the hourly write of the roll last did for the person; null where it has done nothing for them.
     */
    public function __construct(
        public PublicId $membershipId,
        public SourceRollWanted $wanted,
        public ?string $sourcePaidThrough,
        public ?string $paidThroughHere,
        public ?SourceRollJudgedBy $judgedBy,
        public ?SourceRollWriteDetails $lastWrite = null,
    ) {}

    /**
     * The same, with what the hourly write of the roll last did for the person.
     *
     * @param  ?SourceRollWriteDetails  $lastWrite  What it did; null for nothing.
     */
    public function withLastWrite(?SourceRollWriteDetails $lastWrite): self
    {
        return new self($this->membershipId, $this->wanted, $this->sourcePaidThrough, $this->paidThroughHere, $this->judgedBy, $lastWrite);
    }
}
