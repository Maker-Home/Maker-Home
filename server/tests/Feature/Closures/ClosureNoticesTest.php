<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Models\Closures\Closure;
use App\Models\Sessions\Session;
use App\Services\Closures\ClosureNotices;
use Tests\Support\FakeActorContext;

/**
 * Who a closure tells itself (docs/design.md EVT-27, D107): the instructors of each session the board asked,
 * and no other instructor; run twice, the notice is handed over for the same cause, so nobody is told
 * twice. A closure whose period has passed is lifted, and no session is restored. Members are told by its
 * announcement, as {@see ClosureAnnouncementsTest} shows.
 */
final class ClosureNoticesTest extends ClosuresTestCase
{
    public function test_a_closure_whose_period_passed_is_lifted_and_no_event_is_restored(): void
    {
        $session = $this->aClass(1);
        $as = $this->boardAdmin();
        $id = (string) $this->declareClosure($this->closureBody([[$session, 'cancel']], 0, 2), $as)->assertStatus(201)->json('id');
        $this->travelTo($this->stored(Closure::class)->where('public_id', $id)->sole()->ends_at->addDay());
        $this->callOperation('GET', '/api/v1/closures/'.$id, headers: $this->boardAdmin())->assertStatus(200)->assertJsonPath('state', 'ended');

        $this->lift($id, $this->boardAdmin())->assertStatus(200)->assertJsonPath('state', 'lifted');

        $this->assertNotNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at, 'Lifting restores no event.');
        $this->travelBack();
    }

    public function test_the_instructors_of_each_event_asked_are_told_and_no_other_instructor(): void
    {
        [$asked, $askedTeacher] = [$this->aClass(3), $this->people->withSignIn()];
        $this->teach($asked, [$askedTeacher]);
        [$canceled, $otherTeacher] = [$this->aClass(5), $this->people->withSignIn()];
        $this->teach($canceled, [$otherTeacher]);
        $id = (string) $this->declareClosure($this->closureBody([[$asked, 'askInstructor'], [$canceled, 'cancel']]), $this->boardAdmin())->assertStatus(201)->json('id');

        $this->assertSame(1, $this->tellInstructors($id), 'One notice is pushed, for the event asked.');

        $this->assertSame([$askedTeacher->id], $this->toldOf(ClosureNotices::INSTRUCTOR_ASKED));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertStringEndsWith('/portal/teaching/'.$asked->public_id, $sent['target']->parameters['link']);
        $this->assertSame('A storm is coming.', $sent['target']->parameters['reason']);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:sendClosureInstructorNotice'), fn (): int => $this->app->make(ClosureNotices::class)->tellInstructors($id, $asked->public_id));
        $again = end($this->notifier->sent);
        $this->assertIsArray($again);
        $this->assertSame($sent['origin'], $again['origin'], 'Run twice, it is handed over for the one cause, so the instructor is told once.');
        $this->assertNotContains($otherTeacher->id, $this->toldOf(ClosureNotices::INSTRUCTOR_ASKED));
    }
}
