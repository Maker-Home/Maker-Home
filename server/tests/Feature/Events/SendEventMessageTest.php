<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\Area;
use App\Enums\Notifications\Channel;
use App\Models\Events\Event;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventMessageNotices;
use App\Services\Events\EventRepository;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\Destinations;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Message the class (docs/design.md EVT-11, EVT-46, NTF-3, MSG-8): each person registered, and the guardians of
 * one under 18, told by `event.messageFromInstructor` on the channels each chose, as every notice is; written into each open thread
 * as the instructor's, so a reply comes back there; the answer counts the people told and names nobody; nothing
 * once the event is canceled; and what an event is to the caller says they may send it exactly where the send
 * takes it.
 */
final class SendEventMessageTest extends InstructorClassActsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The real notifier, made with both transports on, so what each person is sent is recorded.
        foreach ([MessageTransports::class, Destinations::class, MessageDelivery::class, CatalogueNotifier::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
    }

    public function test_a_person_is_told_on_the_channel_they_chose_and_the_thread_holds_the_message(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $account = $this->tieChat($person);
        $entry = $this->app->make(NotificationCatalogue::class)->find(EventMessageNotices::KEY);
        $this->assertNotNull($entry);
        $chosen = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(NotificationPreferenceRepository::class)->change($person, $entry, [Channel::ChatDirectMessage, Channel::Email])));
        $this->assertNotInstanceOf(Refusal::class, $chosen);
        [, $as] = $this->signedIn(person: $teacher);

        $this->message($event, $as)->assertStatus(200)->assertExactJson(['peopleTold' => 1]);
        $this->assertSame(1, $this->sendNotices());

        $thread = $this->stored(RegistrationMessage::class)->where('registration_id', $registration->id)->get()->all();
        $this->assertCount(1, $thread, 'One message in the thread.');
        $this->assertSame(['instructor', 'classMessage', $teacher->id, "Bring safety glasses\n\nWe start at ten sharp."], [$thread[0]->written_as->value, $thread[0]->arrived_by->value, $thread[0]->written_by_person_id, $thread[0]->text]);
        $told = $this->stored(Message::class)->where('person_id', $person->id)->where('notification_key', EventMessageNotices::KEY)->get()->all();
        $this->assertSame([['chatDirectMessage', $thread[0]->public_id]], array_map(static fn (Message $message): array => [$message->channel->value, $message->origin], $told), 'One message, on the channel chosen first, of the thread\'s message, so a reply comes back to the thread.');
        $this->assertCount(1, $this->outbox->to($account));
    }

    public function test_a_general_event_tells_each_person_and_the_guardian_of_a_child_with_no_thread(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        $adult = $this->member();
        $this->registered($event, $adult);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(12);
        $this->registrations->registered($event, $child, [], $guardian);
        [, $as] = $this->signedIn(person: $teacher);

        $this->message($event, $as)->assertStatus(200)->assertJsonPath('peopleTold', 3);
        $this->sendNotices();

        $told = array_values(array_unique(array_map(intval(...), $this->stored(Message::class)->where('notification_key', EventMessageNotices::KEY)->whereIn('person_id', [$adult->id, $child->id, $guardian->id, $teacher->id])->pluck('person_id')->all())));
        $this->assertEqualsCanonicalizing([$adult->id, $child->id, $guardian->id], $told, 'The person, the child and the child\'s guardian; not the instructor.');
        $this->assertSame(0, $this->stored(RegistrationMessage::class)->whereIn('registration_id', $this->stored(Registration::class)->where('event_id', $event->id)->select('id'))->count(), 'A general event has no thread.');
    }

    public function test_a_canceled_event_takes_no_message(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(10));
        $this->registered($event);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->cancel($event, 'The room flooded.'));

        $this->message($event, $admin)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');

        $this->assertSame(0, $this->sendNotices(), 'Nothing is sent.');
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
            $this->assertSame([$expected, $expected], [$may, $sent === 200], $what.': the answer and the send agree.');
        };

        $agree($event, $teacher, true, 'The instructor of a live class');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->cancel($canceled, 'The kiln room is closed.'));
        $agree($canceled, $other, false, 'A canceled class');
        $meetings = $this->meetings($event);
        $this->travelTo($this->app->make(EventInstructors::class)->getAuthorizationEndsAt($meetings[count($meetings) - 1]->ends_at));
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
}
