<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Enums\Sessions\ProgramAudience;

/**
 * Who can come, as the API gives it (docs/design.md EVT-1, AGE-4, R570): one group, in one shape wherever
 * it is answered, a program's and every session's. It says who it is for and gives the line for every age
 * band, youngest first. A session's is its program's, read at the moment of the answer.
 */
final readonly class WhoCanCome
{
    /**
     * @param  ProgramAudience  $audience  Who it is for: everyone, or members.
     * @param  list<WhoCanComeLine>  $ageLines  A line for every age band as the bands are set now, youngest first.
     */
    public function __construct(
        public ProgramAudience $audience,
        public array $ageLines,
    ) {}
}
