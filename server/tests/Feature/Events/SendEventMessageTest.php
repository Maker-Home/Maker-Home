<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Broadcasts\Broadcast;
use App\Models\Events\Event;
use App\Models\MailingLists\MailingList;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A message to the people registered for an event (docs/design.md EVT-11, MSG-3, MSG-4, MSG-8): one broadcast,
 * its send ordered at once, to the computed list of the event's registrants, found and not made again by
 * the next message. A repeat with the same key sends once. The send reaches each person registered and the
 * guardians of one under 18, and nobody once the event is canceled. What an event is to the caller says they may
 * message its people exactly where the send accepts their message. The answer counts whom it reaches and
 * names nobody registered, and the broadcast is listed among the admins' broadcasts with its maker.
 */
final class SendEventMessageTest extends InstructorClassActsTestCase
{
    public function test_a_message_is_one_broadcast_to_the_events_computed_list_found_and_not_made_again(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        $this->registered($event);
        $this->registered($event);
        [, $as] = $this->signedIn(person: $teacher);

        $first = $this->message($event, $as)->assertStatus(201)->assertJsonPath('status', 'scheduled')
            ->assertJsonPath('channels', ['email'])->assertJsonPath('recipientCounts', [['channel' => 'email', 'recipients' => 2]])
            ->assertJsonPath('sendOrderedBy.id', $teacher->public_id);
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));
        $second = $this->message($event, $as, subject: 'One more thing')->assertStatus(201);

        $lists = $this->stored(MailingList::class)->where('people_set', PeopleSetKey::EventRegistrants->value)->where('people_set_record', $event->public_id)->get()->all();
        $this->assertCount(1, $lists, 'The list is made once for the event.');
        $this->assertSame([MailingListType::Computed, 'Sample class for ages: registrants'], [$lists[0]->type, $lists[0]->name]);
        foreach ([$first, $second] as $answer) {
            $broadcast = $this->broadcast((string) $answer->json('id'));
            $this->assertSame([$teacher->id, $teacher->id], [$broadcast->made_by_person_id, $broadcast->ordered_by_person_id]);
            $this->assertSame([$lists[0]->public_id], array_map(static fn (array $list): string => (string) $list['id'], (array) $answer->json('lists')));
        }
        [, $admin] = $this->signedIn([Permission::MessagesBroadcastView]);
        $listed = array_map(static fn (array $row): string => (string) $row['id'], (array) $this->callOperation('GET', '/api/v1/broadcasts', headers: $admin)->assertStatus(200)->json('items'));
        $this->assertContains($first->json('id'), $listed, 'It is listed among the admins\' broadcasts.');
    }

    public function test_a_repeat_with_the_same_key_sends_once(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        $this->registered($event);
        [, $as] = $this->signedIn(person: $teacher);
        $before = $this->stored(Broadcast::class)->count();

        $key = 'message-'.$this->unknownId()->value;
        $first = $this->message($event, $as, $key)->assertStatus(201);
        $again = $this->message($event, $as, $key)->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame($before + 1, $this->stored(Broadcast::class)->count());
    }

    public function test_the_send_reaches_each_registrant_and_the_guardian_of_one_under_18_and_not_the_instructor(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        $adult = $this->member();
        $this->registered($event, $adult);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(12);
        $this->registrations->registered($event, $child, [], $guardian);
        $this->confirmEmail($guardian);
        $this->confirmEmail($child);
        [, $as] = $this->signedIn(person: $teacher);

        $sent = $this->message($event, $as)->assertStatus(201)->assertJsonPath('recipientCounts.0.recipients', 3);
        $this->tick();

        $expected = [$adult->id, $child->id, $guardian->id];
        sort($expected);
        $this->assertSame($expected, $this->reached($this->broadcast((string) $sent->json('id'))));
    }

    public function test_a_canceled_event_reaches_nobody_and_takes_no_new_message(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(10));
        $this->registered($event);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $sent = $this->message($event, $admin)->assertStatus(201);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($event, 'The room flooded.'));
        $before = $this->stored(Broadcast::class)->count();

        $this->tick();
        $this->message($event, $admin)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');

        $this->assertSame([], $this->reached($this->broadcast((string) $sent->json('id'))), 'Canceled before its send started, it reached nobody.');
        $this->assertSame($before, $this->stored(Broadcast::class)->count(), 'Nothing new was made.');
    }

    public function test_may_message_on_the_event_s_answer_is_what_the_send_answers_the_same_caller(): void
    {
        // Classes for everyone: a class for members is answered short to an instructor outside its audience, who
        // is told nothing of what it is to them once it is canceled or their reach has ended.
        [$event, $teacher] = $this->classForEveryone(3);
        $this->registered($event);
        [$canceled, $other] = $this->classForEveryone(5);
        $this->registered($canceled);
        $agree = function (Event $class, Person $person, bool $expected, string $what): void {
            [, $as] = $this->signedIn(person: $person);
            $may = $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $as)->assertStatus(200)->json('yours.mayMessage');
            $sent = $this->message($class, $as)->getStatusCode();
            $this->assertSame([$expected, $expected], [$may, $sent === 201], $what.': the answer and the send agree.');
        };

        $agree($event, $teacher, true, 'The instructor of a live class');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($canceled, 'The kiln room is closed.'));
        $agree($canceled, $other, false, 'A canceled class');
        $meetings = $this->meetings($event);
        $this->travelTo($this->app->make(EventInstructors::class)->reachEndsAt($meetings[count($meetings) - 1]->ends_at));
        $agree($event, $teacher, false, 'The instructor whose reach over the class has ended');
    }

    /**
     * A free class for everyone of a new course, some days from now, and a person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @return array{0: Event, 1: Person}
     */
    private function classForEveryone(int $days): array
    {
        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $event = $this->events->twoPriceClass($this->ground->area(), $this->category, $course, $this->at($days));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);

        return [$event, $teacher];
    }

    /**
     * Confirm a person's email address, as following the link of its confirmation does, so a list reaches it.
     *
     * @param  Person  $person  The person.
     */
    private function confirmEmail(Person $person): void
    {
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person): bool {
            $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'email')->firstOrFail();
            $point->confirmed_at = CarbonImmutable::now()->utc();
            $point->save();

            return true;
        }));
    }
}
