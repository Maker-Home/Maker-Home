<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;
use App\Support\Tasks\FirstTermDetails;

/**
 * The membership a task of the list Members without access yet is about, as the API gives it (MEM-24,
 * QUE-3): its plan, the program its holder has not completed, and the day its first term started at
 * the limit on the first term's start.
 */
#[Example(['membershipId' => 'Jx4pS9mC', 'startedOn' => '2030-05-01'])]
final readonly class TaskFirstTerm
{
    /**
     * @param  PublicId  $membershipId  The membership.
     * @param  Reference  $plan  Its plan.
     * @param  Reference  $program  The program its plan names, which the holder has not completed.
     * @param  string  $startedOn  The day its first term started.
     */
    public function __construct(
        public PublicId $membershipId,
        #[References('plan')] public Reference $plan,
        #[References('program')] public Reference $program,
        #[Format(StringFormat::Date)] public string $startedOn,
    ) {}

    /**
     * The answer for the membership.
     *
     * @param  FirstTermDetails  $facts  What the task list found.
     */
    public static function of(FirstTermDetails $facts): self
    {
        return new self($facts->membershipId, $facts->plan, $facts->program, $facts->startedOn);
    }
}
