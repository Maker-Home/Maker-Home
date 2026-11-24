<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Models\Broadcasts\Broadcast;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Support\Refusal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who may change an event's text and picture and message the people registered for it (docs/design.md
 * EVT-11, PRM-12, PRM-15, SEC-2): the full set, as permissions are. An instructor of a general event does
 * all three with a live second factor, and an instructor of a class messages it and is refused its own
 * text and picture, which are its course's; an instructor of another class of the same course, a registrant, a
 * member with no relationship, a person taken off the class, the instructor of a class that is over or
 * canceled are each answered as for an event that does not exist, and change and send nothing; an
 * instructor whose second factor is not live is refused as for check-in; the events role does all three
 * for any event, nobody teaching it; and a personal token of the instructor and a key given the
 * permissions each do what the permissions allow.
 */
final class InstructorClassReachTest extends InstructorClassActsTestCase
{
    public function test_an_instructor_of_the_class_changes_its_text_and_picture_and_messages_its_registrants(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        $this->registered($event);
        [, $as] = $this->signedIn(person: $teacher);

        $this->allThree($event, $as, 'the instructor');
    }

    public function test_nobody_else_reaches_the_class_and_nothing_is_changed_or_sent(): void
    {
        $course = $this->ground->membersCourse($this->money(0), 10);
        [$event, $teacher] = $this->taughtEvent();
        [, $otherTeacher] = $this->taughtClass(courseId: $course->id);
        $registrant = $this->member();
        $this->registered($event, $registrant);
        $cases = [
            'an instructor of another class' => $this->signedIn(person: $otherTeacher)[1],
            'a registrant' => $this->signedIn(person: $registrant)[1],
            'a member with no relationship' => $this->signedIn(person: $this->member())[1],
        ];
        foreach ($cases as $what => $as) {
            $this->assertNotFoundForAll($event, $as, $what);
        }
        $this->assertNothingChanged($event);
        [, $as] = $this->signedIn(person: $teacher);
        $this->allThree($event, $as, 'the instructor after them');
    }

    public function test_a_sibling_class_of_the_same_course_is_not_reached_by_its_instructor(): void
    {
        $course = $this->ground->membersCourse($this->money(0), 10);
        [$own, $teacher] = $this->taughtClass(courseId: $course->id);
        [$sibling] = $this->taughtClass(10, $course->id);
        [, $as] = $this->signedIn(person: $teacher);

        $this->assertNotFoundForAll($sibling, $as, 'a sibling class');
        $this->assertNothingChanged($sibling);
        // Their own class is reached, and its own picture is refused: a class's picture is its course's.
        $this->setPicture($own, $as)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonPath('error.fields.picture', "A class's picture is its course's. Change it on the course.");
        $this->removePicture($own, $as)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');
    }

    public function test_a_person_taken_off_the_class_reaches_it_no_more(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $as] = $this->signedIn(person: $teacher);
        $this->setPicture($event, $as)->assertStatus(200);
        $this->removePicture($event, $as)->assertStatus(200);

        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$this->people->withSignIn()]));

        $this->assertNotFoundForAll($event, $as, 'taken off the class');
        $this->assertNothingChanged($event);
    }

    public function test_the_instructor_of_a_class_that_is_over_or_canceled_reaches_it_no_more(): void
    {
        [$over, $overTeacher] = $this->taughtClass(1);
        [$canceled, $canceledTeacher] = $this->taughtClass(3);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($canceled, 'The room flooded.'));
        $this->travelTo($this->meetings($over)[0]->ends_at->addDays(4));

        $this->assertNotFoundForAll($over, $this->signedIn(person: $overTeacher)[1], 'over');
        $this->assertNotFoundForAll($canceled, $this->signedIn(person: $canceledTeacher)[1], 'canceled');
        $this->assertNothingChanged($over);
        $this->assertNothingChanged($canceled);
    }

    public function test_an_instructor_whose_second_factor_is_not_live_is_refused_as_for_check_in(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $text = $this->answered($this->changeText($event, ['description' => 'New words.'], $lapsed), 403, 'text')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('edit an event you teach', (string) $text->json('error.message'));
        $this->answered($this->setPicture($event, $lapsed), 403, 'picture')->assertJsonPath('error.code', 'secondFactorNeeded');
        $sent = $this->answered($this->message($event, $lapsed), 403, 'message')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('message the people registered for a class you teach', (string) $sent->json('error.message'));
        $this->assertNothingChanged($event);
    }

    public function test_the_events_role_does_all_three_for_any_event_nobody_teaching_it(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(10));
        $this->registered($event);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->allThree($event, $admin, 'the events role');
    }

    public function test_a_personal_token_of_the_instructor_and_a_key_given_the_permissions_each_do_all_three(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        $this->registered($event);
        // The instructor signs in once, with a second factor, so their powers are live for their personal token.
        $this->signedIn(person: $teacher);
        $token = $this->callers->withPersonalToken($teacher)['headers'];
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsEventTextEdit, Permission::EventsEventMessage]);

        $this->allThree($event, $token, 'a personal token');
        $this->allThree($event, KeysAlone::headers($key), 'a key');
        $byKey = $this->stored(Broadcast::class)->where('made_by_integration_key_id', $key->key->id)->sole();
        $this->assertSame([null, $key->key->id], [$byKey->ordered_by_person_id, $byKey->ordered_by_integration_key_id], 'The key is who made and ordered it.');
    }

    /**
     * Change an event's text, set and remove its picture and send a message to its registrants, each
     * taken, as one caller.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function allThree(Event $event, array $as, string $who): void
    {
        $words = 'Words of '.$who.'.';
        $this->answered($this->changeText($event, ['description' => $words], $as), 200, $who.', text')->assertJsonPath('description', $words);
        $this->answered($this->setPicture($event, $as), 200, $who.', picture');
        $this->answered($this->removePicture($event, $as), 200, $who.', picture removed');
        $this->answered($this->message($event, $as), 201, $who.', message')->assertJsonPath('status', 'scheduled');
    }

    /**
     * That each of the four calls is answered as for an event that does not exist.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function assertNotFoundForAll(Event $event, array $as, string $who): void
    {
        $missing = $this->callOperationFromRead('PATCH', '/api/v1/events/'.$this->unknownId()->value.'/text', ['description' => 'Words.'], $as);
        $calls = [
            'text' => $this->changeText($event, ['description' => 'Words.'], $as),
            'picture' => $this->setPicture($event, $as),
            'picture removed' => $this->removePicture($event, $as),
            'message' => $this->message($event, $as),
        ];
        foreach ($calls as $what => $response) {
            /** @var TestResponse<Response> $response */
            $this->answered($response, 404, $who.', '.$what)->assertJsonPath('error.code', 'notFound');
            $this->assertSame($missing->json('error.message'), $response->json('error.message'), $who.', '.$what.': the same words as an event that does not exist.');
        }
    }

    /**
     * That an event has no picture, its text is what it was made with, and no message of it was made.
     *
     * @param  Event  $event  The event.
     */
    private function assertNothingChanged(Event $event): void
    {
        $this->assertSame(0, $this->stored(EventPicture::class)->where('event_id', $event->id)->count(), 'No picture.');
        $this->assertSame((string) $event->description, (string) $this->stored(Event::class)->whereKey($event->id)->sole()->description, 'The text stands.');
        $this->assertSame([], $this->broadcastsOf($event), 'Nothing sent.');
    }

    /**
     * The row keys of the broadcasts to an event's list of registrants.
     *
     * @param  Event  $event  The event.
     * @return list<int>
     */
    private function broadcastsOf(Event $event): array
    {
        return array_values(array_map(intval(...), $this->stored(Broadcast::class)
            ->join('broadcast_lists', 'broadcast_lists.broadcast_id', '=', 'broadcasts.id')
            ->join('mailing_lists', 'mailing_lists.id', '=', 'broadcast_lists.mailing_list_id')
            ->where('mailing_lists.people_set_record', $event->public_id)
            ->pluck('broadcasts.id')->all()));
    }
}
