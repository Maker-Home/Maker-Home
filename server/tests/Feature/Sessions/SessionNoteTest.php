<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Models\Sessions\Session;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who writes a session's note (docs/design.md EVT-1, EVT-11): changeSession, by whoever manages sessions, and
 * by an instructor of the session, a session's host among them, while their powers over it last. An instructor
 * writes the note alone: one who sends any other fact is refused naming the permission that changes it, and
 * nothing is written; a person who does not teach the session is refused as for any session they may not change.
 */
final class SessionNoteTest extends InstructorSessionActsTestCase
{
    public function test_an_instructor_of_a_class_and_the_host_of_an_event_write_the_note_of_their_session(): void
    {
        foreach ([$this->taughtClass(), $this->taughtSession()] as [$session, $teacher]) {
            [, $as] = $this->signedIn(person: $teacher);

            $this->changeNote($session, ['note' => 'Bring safety glasses.'], $as)->assertStatus(200)->assertJsonPath('note', 'Bring safety glasses.');
            $this->assertSame('Bring safety glasses.', $this->fresh($session)->note);
            $this->changeNote($session, ['note' => null], $as)->assertStatus(200)->assertJsonPath('note', null);
            $this->assertNull($this->fresh($session)->note);
        }
    }

    public function test_an_instructor_who_sends_more_than_the_note_and_a_person_who_does_not_teach_the_session_change_nothing(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        [, $other] = $this->signedIn(person: $this->people->withSignIn());

        $this->changeNote($session, ['note' => 'Moved indoors.', 'guestLimit' => 2], $as)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'events.session.edit');
        $this->changeNote($session, ['note' => 'Moved indoors.'], $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull($this->fresh($session)->note);
    }

    /**
     * Press Save on a session's note, or on whatever else is sent.
     *
     * @param  Session  $session  The session.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function changeNote(Session $session, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, $body, $as);
    }
}
