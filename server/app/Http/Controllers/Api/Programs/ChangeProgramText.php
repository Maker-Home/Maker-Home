<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\ChangeProgramTextRequest;
use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Programs\ProgramResources;
use App\Services\Programs\Programs;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Change the text of a program (docs/design.md EVT-1, EVT-11, POR-12): its description, where what to
 * bring and wear and the materials are written, and nothing else of it, so its name, rules, prices, seats
 * and categories stay as they are. It is the change a person on the program's list of instructors makes of
 * it, beside its picture. The change is made as changeProgram makes it: under the program's lock, audited
 * with who made it, and every session of it still shown is announced as changed, which each place it is
 * posted takes. A retired program's text is still changed, as changeProgram still changes a retired program.
 */
final readonly class ChangeProgramText
{
    /**
     * @param  Programs  $programs  Changes the program.
     * @param  ProgramResources  $resources  The answer.
     */
    public function __construct(
        private Programs $programs,
        private ProgramResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeProgramTextRequest  $request  The text.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     */
    public function __invoke(ChangeProgramTextRequest $request, ProgramRecord|ProgramForAudience $programId): Program|Refusal
    {
        $program = $this->programs->change(ProgramForAudience::programOf($programId), $request->change());

        return $program instanceof Refusal ? $program : $this->resources->program($program, Caller::of($request));
    }
}
