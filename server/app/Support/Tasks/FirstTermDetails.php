<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Http\Resources\Reference;
use App\Support\PublicId;

/**
 * What a task of the list Members without access yet is about (docs/design.md MEM-24, QUE-3): the membership
 * whose first term started at the limit on its start, its plan, the program its holder has not completed, and
 * the day the term started. Computed when the task is read.
 */
final readonly class FirstTermDetails
{
    /**
     * @param  PublicId  $membershipId  The membership.
     * @param  Reference  $plan  Its plan.
     * @param  Reference  $program  The program its plan names, which the holder has not completed.
     * @param  string  $startedOn  The day the first term started, `Y-m-d`.
     */
    public function __construct(
        public PublicId $membershipId,
        public Reference $plan,
        public Reference $program,
        public string $startedOn,
    ) {}
}
