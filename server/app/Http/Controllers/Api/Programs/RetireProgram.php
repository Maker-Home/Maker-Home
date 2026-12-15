<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Programs\ProgramResources;
use App\Services\Programs\Programs;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use Illuminate\Http\Request;

/**
 * Retire a program (docs/design.md EVT-1): it is listed no more and offered to no new session, and it is
 * kept, with its lines, for the sessions that name it. A program retired already is answered as it is.
 */
final readonly class RetireProgram
{
    /**
     * @param  Programs  $programs  The programs.
     * @param  ProgramResources  $resources  The answer.
     */
    public function __construct(
        private Programs $programs,
        private ProgramResources $resources,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     */
    public function __invoke(Request $request, ProgramRecord|ProgramForAudience $programId): Program
    {
        return $this->resources->program($this->programs->retire(ProgramForAudience::programOf($programId)), Caller::of($request));
    }
}
