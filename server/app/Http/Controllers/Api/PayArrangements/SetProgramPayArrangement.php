<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Requests\PayArrangements\SetProgramPayArrangementRequest;
use App\Http\Resources\InstructorPay\PayArrangement;
use App\Models\Programs\Program;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Programs\ClassOnly;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Set how the instructors of every session of a program are paid (docs/design.md INS-3): the events role or
 * the treasurer sends the type and what it needs, whole, in place of what the program had. Every session of it
 * that states no arrangement of its own follows it from then on. The audit trail keeps what stood before.
 */
final readonly class SetProgramPayArrangement
{
    /**
     * @param  PayArrangements  $arrangements  Sets it.
     * @param  PayArrangementReader  $reader  The answer.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private PayArrangementReader $reader,
    ) {}

    /**
     * Set it.
     *
     * @param  SetProgramPayArrangementRequest  $request  The arrangement.
     * @param  Program|ProgramForAudience  $programId  The program the path names, as its path resolves it.
     * @return PayArrangement|Refusal A refusal: `currencyRefused` for an amount in another currency than the organization's.
     */
    public function __invoke(SetProgramPayArrangementRequest $request, Program|ProgramForAudience $programId): PayArrangement|Refusal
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

        return $this->reader->ofPrograms([$program])[$program->id];
    }
}
