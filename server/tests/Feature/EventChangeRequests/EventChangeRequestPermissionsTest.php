<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Who may ask for a class to be moved or canceled, and who may decide (docs/design.md EVT-11, PRM-12,
 * PRM-15, SEC-2): the critical test set. An instructor of the class asks; an instructor of another class of
 * the same course, one whose right over the class is over, one with no live second factor, a personal
 * token and a key are refused. An admin who manages events decides; one with the events role's edit level
 * only, and the instructor themselves, with or without a role that does not manage events, are refused.
 * An instructor lists only the requests they asked, and withdraws only their own.
 */
final class EventChangeRequestPermissionsTest extends EventChangeRequestsTestCase
{
    public function test_an_instructor_of_the_class_asks_and_the_request_waits(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);

        $response = $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201);

        $response->assertJsonPath('type', 'cancel')->assertJsonPath('state', 'pending')->assertJsonPath('event.id', $event->public_id)
            ->assertJsonPath('requestedBy.id', $teacher->public_id)->assertJsonPath('reason', 'I have to be away.');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $stored = $this->stored(EventChangeRequest::class)->where('public_id', (string) $response->json('id'))->sole();
        $this->assertSame([$event->id, $teacher->id, 'pending'], [$stored->event_id, $stored->requested_by_person_id, $stored->state->value]);
    }

    public function test_another_classes_instructor_one_whose_right_is_over_no_live_second_factor_a_personal_token_and_a_key_are_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $siblingTeacher] = $this->taughtClass(courseId: $this->courseOf($event)->public_id);
        [, $asOther] = $this->signedIn(person: $siblingTeacher);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $teacher);
        $body = ['type' => 'cancel', 'reason' => 'I have to be away.'];
        $before = $this->stored(EventChangeRequest::class)->count();

        $this->answered($this->ask($event, $body, $asOther), 404, 'another class of the course')->assertJsonPath('error.code', 'notFound');
        $this->answered($this->ask($event, $body, $lapsed), 403, 'no live second factor')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('ask for a change to a class you teach', (string) $this->ask($event, $body, $lapsed)->json('error.message'));
        $this->answered($this->ask($event, $body, $personal), 403, 'a personal token')->assertJsonPath('error.code', 'scopeExcludes');
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, Permission::EventsChangeRequestMake, $event));
        $this->assertTrue(Permission::EventsChangeRequestMake->personOnly(), 'No key may hold it.');

        [$over, $overTeacher] = $this->taughtClass(1);
        $this->travelTo($this->meetings($over)[0]->ends_at->addMinute());
        [, $asOver] = $this->signedIn(person: $overTeacher);
        $this->callOperation('POST', '/api/v1/events/'.$over->public_id.'/attendanceSubmission', headers: $asOver)->assertStatus(200);
        $this->answered($this->ask($over, $body, $asOver), 404, 'over, with attendance submitted');
        $this->travelBack();

        [$canceled, $canceledTeacher] = $this->taughtClass();
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($canceled, 'The room flooded.'));
        $this->answered($this->ask($canceled, $body, $this->signedIn(person: $canceledTeacher)[1]), 404, 'a canceled class');
        $this->assertSame($before, $this->stored(EventChangeRequest::class)->count());
    }

    public function test_an_admin_who_manages_events_decides_and_an_edit_level_admin_and_the_instructor_are_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $id = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $asTeacher)->json('id');
        [, $editor] = $this->signedIn([Permission::EventsAttendanceTake]);
        $this->assertSame('edit', Permission::EventsAttendanceTake->level()?->value, 'The events role\'s edit level gives taking attendance and not managing events.');
        [, $teacherWithRole] = $this->signedIn([Permission::EventsAttendanceTake], person: $teacher);

        foreach (['an admin with the edit level' => $editor, 'the instructor' => $asTeacher, 'the instructor with a role that does not manage events' => $teacherWithRole] as $who => $as) {
            $this->answered($this->approve($id, $as), 403, $who.' approving')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($this->decline($id, $as), 403, $who.' declining')->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);

        $this->approve($id, $this->eventsAdmin())->assertStatus(200)->assertJsonPath('state', 'approved');
        $this->assertNotNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
        $this->answered($this->decline($id, $this->eventsAdmin()), 409, 'decided already')->assertJsonPath('error.code', 'changeRequestDecided');
    }

    public function test_an_instructor_lists_and_withdraws_only_their_own(): void
    {
        [$event, $first] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($event, [$first, $second]);
        [, $asFirst] = $this->signedIn(person: $first);
        [, $asSecond] = $this->signedIn(person: $second);
        $firstId = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $asFirst)->assertStatus(201)->json('id');
        $this->answered($this->callOperation('DELETE', '/api/v1/eventChangeRequests/'.$firstId, headers: $asSecond), 404, 'another instructor withdrawing');
        $this->callOperation('DELETE', '/api/v1/eventChangeRequests/'.$firstId, headers: $asFirst)->assertStatus(204);
        $secondId = (string) $this->ask($event, $this->moveBody($event), $asSecond)->assertStatus(201)->json('id');

        $listed = fn (array $as): array => array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/changeRequests', headers: $as)->assertStatus(200)->json('items'));

        $this->assertSame([$firstId], $listed($asFirst));
        $this->assertSame([$secondId], $listed($asSecond));
        $this->assertSame([$secondId, $firstId], $listed($this->eventsAdmin()));
        $this->assertSame(1, $this->stored(EventMeeting::class)->where('event_id', $event->id)->count());
    }
}
