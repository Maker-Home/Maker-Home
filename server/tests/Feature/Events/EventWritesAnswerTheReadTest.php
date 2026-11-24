<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use Carbon\CarbonImmutable;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An event's writes answer the event as reading it gives it to the caller (docs/design.md API-25, ADM-1,
 * EVT-29): a caller who reads every event is answered what readEvent answers them, with the facts that
 * manage it, the pay of its instructors to one who sees it alone; an instructor who changes an event's text
 * is answered it as the calendar answers them, with no online link and no state; a repeat answers each
 * event it made as its read does; submitting a class's attendance answers it as its read does, the facts to
 * an admin alone; and a key that manages events and sees pay and the tax table, but does not read every
 * event, is answered none of the admins' facts.
 */
final class EventWritesAnswerTheReadTest extends InstructorClassActsTestCase
{
    /** What a class's registrations open: no door and no tool, a quarter of an hour either side. */
    private const array ACCESS = ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true];

    public function test_a_write_answers_what_reading_the_event_answers_its_caller_and_an_online_link_to_an_admin_alone(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $online = ['meetings' => [['startsAt' => $this->at(10)->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $this->at(10)->modify('+2 hours')->format('Y-m-d\TH:i:s\Z')]], 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/night'], 'reason' => 'It moves online.'];

        $changed = $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', $online, $admin)->assertStatus(200);
        $this->assertSame($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $admin)->assertStatus(200)->json(), $changed->json(), 'The admin is answered what the read answers them.');
        $changed->assertJsonPath('onlineLink', 'https://meet.example.org/night')->assertJsonPath('state', 'published');
        $this->assertArrayNotHasKey('payArrangement', (array) $changed->json(), 'An admin who does not see money is not given the pay of its instructors.');

        $text = $this->changeText($event, ['description' => 'Bring a headset.'], $asTeacher)->assertStatus(200);
        $this->assertSame($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $asTeacher)->assertStatus(200)->json(), $text->json(), 'The instructor is answered what the read answers them.');
        $text->assertJsonMissingPath('onlineLink')->assertJsonMissingPath('state')->assertJsonMissingPath('createdAt');
        $this->assertStringNotContainsString('meet.example.org', (string) $text->getContent());
    }

    public function test_a_holder_who_sees_the_pay_of_instructors_is_answered_it_and_a_repeat_answers_each_event_as_its_read(): void
    {
        $class = $this->aClass(5);
        $this->teach($class, [$this->people->withSignIn()]);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        [, $paid] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView]);

        $this->assertArrayNotHasKey('payArrangement', (array) $this->callOperationFromRead('PATCH', '/api/v1/events/'.$class->public_id, ['access' => self::ACCESS], $admin)->assertStatus(200)->json());
        $this->assertArrayHasKey('payArrangement', (array) $this->callOperationFromRead('PATCH', '/api/v1/events/'.$class->public_id, ['access' => self::ACCESS], $paid)->assertStatus(200)->json());

        $repeats = (array) $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$paid, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $this->assertCount(2, $repeats);
        foreach ($repeats as $made) {
            $this->assertSame($this->callOperation('GET', '/api/v1/events/'.$made['id'], headers: $paid)->assertStatus(200)->json(), $made);
            $this->assertArrayHasKey('payArrangement', $made);
        }
    }

    public function test_submitting_attendance_answers_the_class_as_its_read_with_the_facts_to_an_admin_alone(): void
    {
        [$byAdmin] = $this->taughtClass(2);
        [$byTeacher, $teacher] = $this->taughtClass(2);
        $this->travelTo(CarbonImmutable::instance($this->meetings($byTeacher)[0]->starts_at)->addMinutes(30));
        [, $admin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $submitted = $this->callOperationFromRead('POST', '/api/v1/events/'.$byAdmin->public_id.'/submitAttendance', headers: [...$admin, 'Idempotency-Key' => 'submit-'.$this->unknownId()->value])->assertStatus(200);
        $taught = $this->callOperationFromRead('POST', '/api/v1/events/'.$byTeacher->public_id.'/submitAttendance', headers: [...$asTeacher, 'Idempotency-Key' => 'submit-'.$this->unknownId()->value])->assertStatus(200);

        $this->assertSame($this->callOperation('GET', '/api/v1/events/'.$byAdmin->public_id, headers: $admin)->assertStatus(200)->json(), $submitted->json(), 'The admin is answered what the read answers them.');
        $submitted->assertJsonPath('state', 'published')->assertJsonPath('mayTakeAttendance', true);
        $this->assertIsString($submitted->json('createdAt'));
        $this->assertIsString($submitted->json('attendanceSubmittedAt'));
        $this->assertArrayHasKey('access', (array) $submitted->json());
        $this->assertSame($this->callOperation('GET', '/api/v1/events/'.$byTeacher->public_id, headers: $asTeacher)->assertStatus(200)->json(), $taught->json(), 'The instructor is answered what the read answers them.');
        foreach (['state', 'private', 'onlineLink', 'createdAt', 'publishedAt', 'access', 'payArrangement', 'taxClasses', 'listings'] as $fact) {
            $taught->assertJsonMissingPath($fact);
        }
    }

    public function test_a_key_that_manages_events_and_sees_pay_and_the_tax_table_but_does_not_read_every_event_is_answered_none_of_the_admins_facts(): void
    {
        [$event] = $this->taughtEvent();
        $without = ['MH-Integration-Key' => KeysAlone::make($this->app, $this->people, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MoneyTaxTableView])->text->text()];
        $with = ['MH-Integration-Key' => KeysAlone::make($this->app, $this->people, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MoneyTaxTableView])->text->text()];
        $facts = ['state', 'private', 'onlineLink', 'lengthSeconds', 'recordedAt', 'createdAt', 'publishedAt', 'firstOfRunId', 'runEndsOn', 'recurrence', 'access', 'waitlistModeOwn', 'instructorsNotCertified', 'mayTakeAttendance', 'payArrangement', 'listings', 'taxClasses'];

        $given = (array) $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['access' => self::ACCESS], $with)->assertStatus(200)->json();
        $answer = (array) $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['access' => self::ACCESS], $without)->assertStatus(200)->json();

        foreach (['state', 'access', 'payArrangement', 'taxClasses'] as $fact) {
            $this->assertArrayHasKey($fact, $given, 'A key that reads every event is given '.$fact.'.');
        }
        foreach ($facts as $fact) {
            $this->assertArrayNotHasKey($fact, $answer, 'A key that does not read every event is given no '.$fact.'.');
        }
    }
}
