<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionLink;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who may set a session's links and message the people registered for it (docs/design.md EVT-11, PRM-12,
 * PRM-15, SEC-2): the full set, as permissions are. An instructor of a session, of a class or of an event,
 * does both with a live second factor; an instructor of another session of the same program, a registrant, a
 * member with no relationship, a person taken off the session, the instructor of a class that is over or
 * canceled are each refused naming a permission, exactly as for a session that does not exist, and change
 * and send nothing; an instructor whose second factor is not live is refused as for check-in; the events
 * role does both for any session, nobody teaching it; and a personal token of the instructor and a key given
 * the permissions each do what the permissions allow. A session's description and picture are its program's,
 * so no instructor sets them on a session.
 */
final class InstructorSessionAuthorizationTest extends InstructorSessionActsTestCase
{
    public function test_an_instructor_of_the_session_sets_its_links_and_messages_its_registrants(): void
    {
        [$session, $teacher] = $this->taughtSession();
        $this->registered($session);
        [, $as] = $this->signedIn(person: $teacher);

        $this->both($session, $as, 'the instructor');
    }

    public function test_nobody_else_reaches_the_session_and_nothing_is_changed_or_sent(): void
    {
        $program = $this->ground->membersProgram($this->money(0), 10);
        [$session, $teacher] = $this->taughtSession();
        [, $otherTeacher] = $this->taughtClass(programId: $program->id);
        $registrant = $this->member();
        $this->registered($session, $registrant);
        $cases = [
            'an instructor of another class' => $this->signedIn(person: $otherTeacher)[1],
            'a registrant' => $this->signedIn(person: $registrant)[1],
            'a member with no relationship' => $this->signedIn(person: $this->member())[1],
        ];
        foreach ($cases as $what => $as) {
            $this->assertRefusedForBoth($session, $as, $what);
        }
        $this->assertNothingChanged($session);
        [, $as] = $this->signedIn(person: $teacher);
        $this->both($session, $as, 'the instructor after them');
    }

    public function test_a_sibling_class_of_the_same_program_is_not_reached_by_its_instructor(): void
    {
        $program = $this->ground->membersProgram($this->money(0), 10);
        [$own, $teacher] = $this->taughtClass(programId: $program->id);
        [$sibling] = $this->taughtClass(10, $program->id);
        [, $as] = $this->signedIn(person: $teacher);

        $this->assertRefusedForBoth($sibling, $as, 'a sibling class');
        $this->assertNothingChanged($sibling);
        // Their own class is reached.
        $this->answered($this->setLinks($own, [['title' => 'Their own', 'description' => '', 'url' => 'https://example.org/own']], $as), 200, 'their own class');
    }

    public function test_a_person_taken_off_the_session_reaches_it_no_more(): void
    {
        [$session, $teacher] = $this->taughtSession();
        [, $as] = $this->signedIn(person: $teacher);
        $this->answered($this->setLinks($session, [['title' => 'Notes', 'description' => '', 'url' => 'https://example.org/notes']], $as), 200, 'before');
        $this->answered($this->setLinks($session, [], $as), 200, 'cleared');

        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$this->people->withSignIn()]));

        $this->assertRefusedForBoth($session, $as, 'taken off the session');
        $this->assertNothingChanged($session);
    }

    public function test_the_instructor_of_a_class_that_is_over_or_canceled_reaches_it_no_more(): void
    {
        [$over, $overTeacher] = $this->taughtClass(1);
        [$canceled, $canceledTeacher] = $this->taughtClass(3);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The room flooded.'));
        $this->travelTo($this->fresh($over)->ends_at->addDays(4));

        $this->assertRefusedForBoth($over, $this->signedIn(person: $overTeacher)[1], 'over');
        $this->assertRefusedForBoth($canceled, $this->signedIn(person: $canceledTeacher)[1], 'canceled');
        $this->assertNothingChanged($over);
        $this->assertNothingChanged($canceled);
    }

    public function test_an_instructor_whose_second_factor_is_not_live_is_refused_as_for_check_in(): void
    {
        [$session, $teacher] = $this->taughtSession();
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $links = $this->answered($this->setLinks($session, [['title' => 'Notes', 'description' => '', 'url' => 'https://example.org/notes']], $lapsed), 403, 'links')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('edit an event you teach', (string) $links->json('error.message'));
        $sent = $this->answered($this->message($session, $lapsed), 403, 'message')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('message the people registered for a class you teach', (string) $sent->json('error.message'));
        $this->assertNothingChanged($session);
    }

    public function test_the_events_role_does_both_for_any_session_nobody_teaching_it(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(10));
        $this->registered($session);
        [$person, $admin] = $this->signedIn();
        $this->grantStartingRole($person, 'events');
        $this->both($session, $admin, 'the events role');
    }

    public function test_a_personal_token_of_the_instructor_and_a_key_given_the_permissions_each_do_both(): void
    {
        [$session, $teacher] = $this->taughtSession();
        $this->registered($session);
        // The instructor signs in once, with a second factor, so their powers are live for their personal token.
        $this->signedIn(person: $teacher);
        $token = $this->callers->withPersonalToken($teacher)['headers'];
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionLinkEdit, Permission::EventsSessionMessage]);

        $this->both($session, $token, 'a personal token');
        $this->both($session, KeysAlone::headers($key), 'a key');
    }

    /**
     * Set a session's links and send a message to its registrants, each taken, as one caller.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function both(Session $session, array $as, string $who): void
    {
        $words = 'Notes of '.$who;
        $this->answered($this->setLinks($session, [['title' => $words, 'url' => 'https://example.org/notes']], $as), 200, $who.', links');
        $this->assertSame([$words], $this->stored(SessionLink::class)->where('session_id', $session->id)->pluck('title')->all(), $who.', links kept');
        $this->answered($this->message($session, $as), 200, $who.', message')->assertJsonPath('peopleTold', 1);
    }

    /**
     * That each of the two calls is refused naming a permission, exactly as the same call on a session that
     * does not exist: the caller reaches no session by a key, so the two are told apart by nothing.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function assertRefusedForBoth(Session $session, array $as, string $who): void
    {
        $none = new Session;
        $none->public_id = $this->unknownId()->value;
        $calls = [
            'links' => fn (Session $at): TestResponse => $this->setLinks($at, [['title' => 'Notes', 'description' => '', 'url' => 'https://example.org/notes']], $as),
            'message' => fn (Session $at): TestResponse => $this->message($at, $as),
        ];
        foreach ($calls as $what => $call) {
            /** @var TestResponse<Response> $response */
            $response = $call($session);
            /** @var TestResponse<Response> $missing */
            $missing = $call($none);
            $this->answered($response, 403, $who.', '.$what)->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($missing, 403, $who.', '.$what.', no session');
            $this->assertSame(array_diff_key((array) $missing->json('error'), ['requestId' => true]), array_diff_key((array) $response->json('error'), ['requestId' => true]), $who.', '.$what.': the same refusal as a session that does not exist.');
        }
    }

    /**
     * That a session lists no links and no message of it was made.
     *
     * @param  Session  $session  The session.
     */
    private function assertNothingChanged(Session $session): void
    {
        $this->assertSame(0, $this->stored(SessionLink::class)->where('session_id', $session->id)->count(), 'No links.');
        $this->assertSame(0, $this->messagesTo($session), 'Nothing sent.');
    }

    /**
     * How many messages to a session's registrants wait to be sent.
     *
     * @param  Session  $session  The session.
     */
    private function messagesTo(Session $session): int
    {
        return DB::table('jobs')->where('payload', 'like', '%SendSessionMessageNotices%')->where('payload', 'like', '%'.$session->public_id.'%')->count();
    }
}
