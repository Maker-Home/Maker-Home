<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\BillingSwitch\SourceRollJudgedBy;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Tasks\SourceRollDetails;

/**
 * What the import source should show of one person a membership this system bills covers, as the API
 * gives it on a task of the list out of step with the source (MIG-42): the membership,
 * whether the person should be in force, not in force or added there, the last day the source says the
 * person's record is paid through, the last day the membership is paid for here, whose records at the
 * source the person is judged by, and what the hourly write of the roll last did for the person.
 */
#[Example(['membershipId' => 'Jx4pS9mC', 'wanted' => 'inForce', 'sourcePaidThrough' => '2030-04-14', 'paidThroughHere' => '2030-06-14', 'judgedBy' => 'person'])]
final readonly class TaskSourceRoll
{
    /**
     * @param  PublicId  $membershipId  The membership billed here that covers the person.
     * @param  SourceRollWanted  $wanted  What the source should show of the person.
     * @param  ?string  $sourcePaidThrough  The last day the source says the person's record is paid through, `Y-m-d`; null where the source gives none.
     * @param  ?string  $paidThroughHere  The last day the membership is paid for here, `Y-m-d`; null where none is.
     * @param  ?SourceRollJudgedBy  $judgedBy  Whose records at the source the person is judged by: their own, or their household's payer's; null where by none, as for a person wanted added.
     * @param  ?TaskSourceRollWrite  $lastWrite  What the hourly write of the roll last did for the person; null where it has done nothing for them.
     */
    public function __construct(
        public PublicId $membershipId,
        public SourceRollWanted $wanted,
        public ?string $sourcePaidThrough,
        public ?string $paidThroughHere,
        public ?SourceRollJudgedBy $judgedBy,
        public ?TaskSourceRollWrite $lastWrite,
    ) {}

    /**
     * The answer for what the source should show.
     *
     * @param  SourceRollDetails  $facts  What the task list found.
     */
    public static function of(SourceRollDetails $facts): self
    {
        return new self($facts->membershipId, $facts->wanted, $facts->sourcePaidThrough, $facts->paidThroughHere, $facts->judgedBy, $facts->lastWrite === null ? null : TaskSourceRollWrite::of($facts->lastWrite));
    }
}
