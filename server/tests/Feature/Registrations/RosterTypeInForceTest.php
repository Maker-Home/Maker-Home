<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;

/**
 * A class's roster type in force, as the event's answer gives it (docs/design.md EVT-1): its course's key
 * where that key is declared, the standard roster for a key no part declares and for a general event,
 * and left out for a caller who may not read the roster, as the roster's counts are.
 */
final class RosterTypeInForceTest extends AttendanceTestCase
{
    public function test_a_class_answers_its_courses_type_to_a_reader_of_its_roster_and_to_nobody_else(): void
    {
        $class = $this->aClass();
        $this->rosterTypeOf($class, 'onboarding');
        [, $reader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView], person: $this->member(null));
        [, $member] = $this->signedIn(person: $this->member(null));

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'onboarding');
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'onboarding');

        $this->assertArrayNotHasKey('rosterType', (array) $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $member)->assertStatus(200)->json());
    }

    public function test_a_key_no_part_declares_and_a_general_event_answer_the_standard_roster(): void
    {
        $class = $this->aClass();
        $this->rosterTypeOf($class, 'goneAway');
        $general = $this->events->publicMeetups($this->ground->area(), $this->category, $this->at(4), 1)[0];
        [, $reader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView], person: $this->member(null));

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'standard');
        $this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', 'standard');
    }

    /**
     * Give a class's course a roster type as stored, declared or not.
     *
     * @param  Event  $class  The class.
     * @param  string  $key  The key kept.
     */
    private function rosterTypeOf(Event $class, string $key): void
    {
        $this->app->make(MigrationWindow::class)->during(static function () use ($class, $key): void {
            DB::table('courses')->where('id', $class->course_id)->update(['roster_type' => $key]);
        });
    }
}
