<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;

/**
 * A session's roster type in force, as the event's answer gives it (docs/design.md EVT-1): its program's key
 * where that key is declared, the standard roster for a key no part declares and for a session of an event,
 * and left out for a caller who may not read the roster, as the roster's counts are.
 */
final class RosterTypeInForceTest extends AttendanceTestCase
{
    public function test_a_class_answers_its_programs_type_to_a_reader_of_its_roster_and_to_nobody_else(): void
    {
        $session = $this->aClass();
        $this->rosterTypeOf($session, 'onboarding');
        [, $reader] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsRosterView], person: $this->member(null));
        [, $member] = $this->signedIn(person: $this->member(null));

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'onboarding');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'onboarding');

        $this->assertArrayNotHasKey('rosterType', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $member)->assertStatus(200)->json());
    }

    public function test_a_key_no_part_declares_and_a_session_of_an_event_answer_the_standard_roster(): void
    {
        $session = $this->aClass();
        $this->rosterTypeOf($session, 'goneAway');
        $general = $this->sessions->publicMeetups($this->ground->area(), $this->category, $this->at(4), 1)[0];
        [, $reader] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsRosterView], person: $this->member(null));

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'standard');
        $this->callOperation('GET', '/api/v1/sessions/'.$general->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'standard');
    }

    /**
     * Give a class's program a roster type as stored, declared or not.
     *
     * @param  Session  $session  The class.
     * @param  string  $key  The key kept.
     */
    private function rosterTypeOf(Session $session, string $key): void
    {
        $this->app->make(MigrationWindow::class)->during(static function () use ($session, $key): void {
            DB::table('programs')->where('id', $session->program_id)->update(['roster_type' => $key]);
        });
    }
}
