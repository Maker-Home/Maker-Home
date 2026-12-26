<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\BillingSwitch\SourceRollWriteOutcome;
use App\Support\Contract\Example;
use App\Support\Tasks\SourceRollWriteDetails;

/**
 * What the hourly write of the import source's roll last did for the person of a task of the list out
 * of step with the source, as the API gives it (MIG-42): written, what it would write while
 * writing is off, refused by the source, or left for the membership role, with what it was to show, the
 * last day paid it carried, why, and when.
 */
#[Example(['outcome' => 'written', 'wanted' => 'inForce', 'paidThrough' => '2030-06-14', 'detail' => null, 'at' => '2030-05-04T18:30:00Z'])]
final readonly class TaskSourceRollWrite
{
    /**
     * @param  SourceRollWriteOutcome  $outcome  What came of it.
     * @param  SourceRollWanted  $wanted  What the person's record at the source was to show.
     * @param  ?string  $paidThrough  The last day paid it carried, `Y-m-d`; null for a write that carries none.
     * @param  ?string  $detail  Why, where the source refused it or it was left for the membership role; null otherwise.
     * @param  \DateTimeInterface  $at  When.
     */
    public function __construct(
        public SourceRollWriteOutcome $outcome,
        public SourceRollWanted $wanted,
        public ?string $paidThrough,
        public ?string $detail,
        public \DateTimeInterface $at,
    ) {}

    /**
     * The answer for the last write.
     *
     * @param  SourceRollWriteDetails  $facts  What the job kept.
     */
    public static function of(SourceRollWriteDetails $facts): self
    {
        return new self($facts->outcome, $facts->wanted, $facts->paidThrough, $facts->detail, $facts->at);
    }
}
