<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Services\Programs\ProgramInstructors;
use App\Services\TeachingOffers\InstructorsOfTeacherNeeded;
use App\Support\Notifications\NotificationTarget;

/**
 * Who is told that a program or a class needs a teacher (docs/design.md EVT-18, CERT-11): the program's
 * active instructors alone, for both hooks, with the address of the Teaching page. An instructor who is not
 * active is told nothing and still offers to teach.
 */
final class ActiveInstructorsToldTest extends TeachingOffersTestCase
{
    public function test_only_the_active_instructors_are_told_for_a_program_and_for_a_class(): void
    {
        $program = $this->neededProgram();
        [$active] = $this->teacherOf($program);
        [$resting] = $this->teacherOf($program);
        $this->assertFalse($this->app->make(ProgramInstructors::class)->change($program, $resting, false));
        $notices = $this->app->make(InstructorsOfTeacherNeeded::class);
        $people = static fn (array $targets): array => array_map(static fn (NotificationTarget $target): ?int => $target->recipient->person?->id, $targets);

        $forProgram = $notices->getTargets($this->notice('program.teacherNeeded'), $this->hook(HookName::ProgramTeacherNeeded, ['programId' => $program->public_id]));
        $this->assertSame([$active->id], $people($forProgram), 'For a program.');
        $this->assertStringEndsWith('/portal/teaching', (string) $forProgram[0]->parameters['link']);

        $session = $this->classIn($program, 48);
        $forSession = $notices->getTargets($this->notice('session.teacherNeeded'), $this->hook(HookName::SessionTeacherNeeded, ['sessionId' => $session->public_id, 'programId' => $program->public_id]));
        $this->assertSame([$active->id], $people($forSession), 'For a class.');
    }

    public function test_an_instructor_who_is_not_active_still_offers_to_teach(): void
    {
        $program = $this->neededProgram();
        [$resting, $as] = $this->teacherOf($program);
        $this->assertFalse($this->app->make(ProgramInstructors::class)->change($program, $resting, false));

        $this->offer($resting, ['programId' => $program->public_id, 'starts' => $this->starts()], $as)->assertStatus(201);
    }
}
