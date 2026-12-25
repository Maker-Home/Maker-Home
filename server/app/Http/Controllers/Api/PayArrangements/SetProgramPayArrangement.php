<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Requests\PayArrangements\SetProgramPayArrangementRequest;
use App\Http\Resources\Programs\Program as ProgramResource;
use App\Models\Programs\Program;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Programs\ClassOnly;
use App\Services\Programs\ProgramResources;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Set how the instructors of every session of a program are paid (INS-3): the events role or
 * the treasurer sends the type and what it needs, whole, in place of what the program had. Every session of it
 * that states no arrangement of its own follows it from then on. The audit trail keeps what stood before. It answers
 * the program as its read gives it, with its new tag.
 */
final readonly class SetProgramPayArrangement
{
    /**
     * @param  PayArrangements  $arrangements  Sets it.
     * @param  ProgramResources  $resources  The answer.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private ProgramResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetProgramPayArrangementRequest  $request  The arrangement.
     * @param  Program|ProgramForAudience  $programId  The program the path names, as its path resolves it.
     * @return ProgramResource|Refusal A refusal: `currencyRefused` for an amount in another currency than the organization's.
     */
    public function __invoke(SetProgramPayArrangementRequest $request, Program|ProgramForAudience $programId): ProgramResource|Refusal
    {
        $program = ProgramForAudience::programOf($programId);
        $notAClass = ClassOnly::ofProgram($program);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $set = $this->arrangements->setForProgram($program, $request->terms());
        if ($set instanceof Refusal) {
            return $set;
        }

        return $this->resources->program($program, Caller::of($request));
    }
}
