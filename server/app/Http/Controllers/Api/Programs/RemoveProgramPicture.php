<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Programs\ProgramPictures;
use App\Services\Programs\ProgramResources;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a program's picture (docs/design.md EVT-1, EVT-38): its file, then its record, so no session of it
 * shows one. Its address is not found from then on. A retired program's is removed too. Each session of it
 * still shown is announced as changed. The answer is the program as its read gives it to the caller, with its
 * new tag.
 */
final readonly class RemoveProgramPicture
{
    /**
     * @param  ProgramPictures  $pictures  Removes the picture.
     * @param  ProgramResources  $resources  The program as its read gives it to the caller.
     */
    public function __construct(
        private ProgramPictures $pictures,
        private ProgramResources $resources,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     * @return Program|Refusal A refusal with code `notFound` where the program has no picture.
     */
    public function __invoke(Request $request, ProgramRecord|ProgramForAudience $programId): Program|Refusal
    {
        $program = ProgramForAudience::programOf($programId);
        $removed = $this->pictures->remove($program);

        return $removed instanceof Refusal ? $removed : $this->resources->program($program->refresh(), Caller::of($request));
    }
}
