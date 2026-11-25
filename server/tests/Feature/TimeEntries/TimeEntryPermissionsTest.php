<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\TimeEntries\EventTimeEntry;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Who may press Start class and End class, correct a time and read a class's times (docs/design.md INS-2,
 * PRM-12, PRM-15, SEC-2). An instructor of the class presses their own entry alone: another person's is
 * refused, asked by an instructor of the same class or by an admin, and so is a person who does not teach
 * the class, one with no live second factor, a personal token and a key. A correction asks its permission
 * and a recent reauthentication, and no key holds it. The list is read by the class's instructors and by
 * a role that sees events, and by nobody else: an instructor reads their own entries alone, each with its
 * own correction, and a role that sees every class's times reads every instructor's, teaching it or not.
 */
final class TimeEntryPermissionsTest extends TimeEntriesTestCase
{
    public function test_an_instructor_presses_their_own_entry_and_no_one_presses_another_persons(): void
    {
        [$event, $first] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($event, [$first, $second]);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->subMinutes(5));
        [, $asFirst] = $this->signedIn(person: $first);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MoneyTimeEntryCorrect, Permission::MembersPersonView]);
        $before = $this->stored(EventTimeEntry::class)->count();

        foreach (['an instructor of the same class' => $asFirst, 'an admin' => $admin] as $who => $as) {
            $this->answered($this->start($meeting, $second, $as), 403, $who.' pressing another person\'s start')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($this->end($meeting, $second, $as), 403, $who.' pressing another person\'s end')->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame($before, $this->stored(EventTimeEntry::class)->count(), 'Nothing is recorded for another person.');

        $answer = $this->start($meeting, $first, $asFirst)->assertStatus(200)
            ->assertJsonPath('instructor.id', $first->public_id)->assertJsonPath('meetingId', $meeting->public_id)->assertJsonPath('eventId', $event->public_id)
            ->assertJsonPath('startedAt', self::iso($meeting->starts_at->subMinutes(5)))->assertJsonPath('stoppedAt', null)->assertJsonPath('correction', null);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->travelBack();
    }

    public function test_one_who_does_not_teach_one_with_no_live_second_factor_a_personal_token_and_a_key_are_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        $stranger = $this->people->withSignIn();
        [, $asStranger] = $this->signedIn(person: $stranger);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $this->answered($this->start($meeting, $stranger, $asStranger), 403, 'a person who does not teach it')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->start($meeting, $teacher, $lapsed), 403, 'no live second factor')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('record or read the times of a class you teach', (string) $this->start($meeting, $teacher, $lapsed)->json('error.message'));
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, Permission::EventsTimeEntryMineStart, $meeting));
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count());
        $this->travelBack();
    }

    public function test_a_correction_asks_its_permission_and_a_recent_reauthentication(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $body = ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'The buttons were not pressed.'];
        [, $eventsAdmin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MembersPersonView]);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $treasurer] = $this->treasurer();

        $this->answered($this->correct($meeting, $teacher, $body, $eventsAdmin), 403, 'an admin who does not manage money')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->correct($meeting, $teacher, $body, $asTeacher), 403, 'the instructor')->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->answered($this->correct($meeting, $teacher, $body, $treasurer), 403, 'no recent reauthentication')->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count());
        $this->reauthentications->given = true;
        $this->correct($meeting, $teacher, $body, $treasurer)->assertStatus(200)->assertJsonPath('startedAt', self::iso($meeting->starts_at));
    }

    public function test_the_list_is_read_by_the_classs_instructors_and_a_role_that_sees_events_and_by_nobody_else(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $viewer] = $this->signedIn([Permission::EventsTimeEntryView]);
        [$other, $otherTeacher] = $this->taughtClass();

        $this->listed($event, $asTeacher)->assertStatus(200)->assertJsonPath('items.0.instructor.id', $teacher->public_id);
        $this->listed($event, $viewer)->assertStatus(200)->assertJsonPath('items.0.instructor.id', $teacher->public_id);
        $this->answered($this->listed($event, $this->signedIn(person: $otherTeacher)[1]), 403, 'an instructor of another class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->listed($event, $this->signedIn(person: $this->member(null))[1]), 403, 'a member who neither teaches it nor holds the level')->assertJsonPath('error.code', 'permissionMissing');
        $this->listed($other, $asTeacher)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_instructor_reads_their_own_times_alone_and_a_role_for_every_class_reads_every_instructors(): void
    {
        [$event, $ann] = $this->taughtClass(3, 2);
        $bob = $this->people->withSignIn();
        [$admin, $asAdmin] = $this->signedIn([Permission::EventsTimeEntryView]);
        $this->teach($event, [$ann, $bob, $admin]);
        [$first] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        $this->start($first, $ann, $this->signedIn(person: $ann)[1])->assertStatus(200);
        $this->travelBack();
        $this->correct($first, $bob, ['startedAt' => self::iso($first->starts_at), 'stoppedAt' => self::iso($first->ends_at), 'reason' => 'Taught the whole meeting from the sign-in sheet.'], $this->treasurer()[1])->assertStatus(200);

        $ofAnn = (array) $this->listed($event, $this->signedIn(person: $ann)[1])->assertStatus(200)->json('items');
        $this->assertSame([$ann->public_id, $ann->public_id], array_column(array_column($ofAnn, 'instructor'), 'id'), 'Her own entry at each meeting, and no other instructor\'s.');
        $this->assertSame(self::iso($first->starts_at), $ofAnn[0]['startedAt']);
        $this->assertSame([null, null], array_column($ofAnn, 'correction'), 'Another\'s correction does not follow.');
        $ofBob = (array) $this->listed($event, $this->signedIn(person: $bob)[1], '?meetingId='.$first->public_id)->assertStatus(200)->json('items');
        $this->assertSame([[$bob->public_id, 'Taught the whole meeting from the sign-in sheet.']], array_map(static fn (array $item): array => [$item['instructor']['id'], $item['correction']['reason'] ?? null], $ofBob), 'His own correction\'s reason follows his entry.');

        foreach (['an admin who teaches it' => $asAdmin, 'an admin who does not' => $this->signedIn([Permission::EventsTimeEntryView])[1]] as $who => $as) {
            $every = (array) $this->listed($event, $as, '?meetingId='.$first->public_id)->assertStatus(200)->json('items');
            $ids = array_column(array_column($every, 'instructor'), 'id');
            sort($ids);
            $expected = [$ann->public_id, $bob->public_id, $admin->public_id];
            sort($expected);
            $this->assertSame($expected, $ids, $who.' reads every instructor\'s');
        }
    }
}
