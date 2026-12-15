<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\Area;
use App\Enums\Notifications\Channel;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Models\Sessions\Session;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\Destinations;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionMessageNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Message the class (docs/design.md EVT-11, EVT-46, NTF-3, MSG-8): each person registered, and the guardians of
 * one under 18, told by `session.messageFromInstructor` on the channels each chose, as every notice is; written into each open thread
 * as the instructor's, so a reply comes back there; the answer counts the people told and names nobody; nothing
 * once the session is canceled; and what an event is to the caller says they may send it exactly where the send
 * takes it.
 */
final class SendSessionMessageTest extends InstructorSessionActsTestCase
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
        [$session, $teacher] = $this->taughtClass();
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $account = $this->tieChat($person);
        $entry = $this->app->make(NotificationCatalogue::class)->find(SessionMessageNotices::KEY);
        $this->assertNotNull($entry);
        $chosen = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(NotificationPreferenceRepository::class)->change($person, $entry, [Channel::ChatDirectMessage, Channel::Email])));
        $this->assertNotInstanceOf(Refusal::class, $chosen);
        [, $as] = $this->signedIn(person: $teacher);

        $this->message($session, $as)->assertStatus(200)->assertExactJson(['peopleTold' => 1]);
        $this->assertSame(1, $this->sendNotices());

        $thread = $this->stored(RegistrationMessage::class)->where('registration_id', $registration->id)->get()->all();
        $this->assertCount(1, $thread, 'One message in the thread.');
        $this->assertSame(['instructor', 'sessionMessage', $teacher->id, "Bring safety glasses\n\nWe start at ten sharp."], [$thread[0]->written_as->value, $thread[0]->arrived_by->value, $thread[0]->written_by_person_id, $thread[0]->text]);
        $told = $this->stored(Message::class)->where('person_id', $person->id)->where('notification_key', SessionMessageNotices::KEY)->get()->all();
        $this->assertSame([['chatDirectMessage', $thread[0]->public_id]], array_map(static fn (Message $message): array => [$message->channel->value, $message->origin], $told), 'One message, on the channel chosen first, of the thread\'s message, so a reply comes back to the thread.');
        $this->assertCount(1, $this->outbox->to($account));
    }

    public function test_a_session_of_an_event_with_a_host_tells_each_person_and_the_guardian_of_a_child_in_each_registrations_thread(): void
    {
        [$session, $teacher] = $this->taughtSession();
        $adult = $this->member();
        $this->registered($session, $adult);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(12);
        $this->registrations->registered($session, $child, [], $guardian);
        [, $as] = $this->signedIn(person: $teacher);

        $this->message($session, $as)->assertStatus(200)->assertJsonPath('peopleTold', 3);
        $this->sendNotices();

        $told = array_values(array_unique(array_map(intval(...), $this->stored(Message::class)->where('notification_key', SessionMessageNotices::KEY)->whereIn('person_id', [$adult->id, $child->id, $guardian->id, $teacher->id])->pluck('person_id')->all())));
        $this->assertEqualsCanonicalizing([$adult->id, $child->id, $guardian->id], $told, 'The person, the child and the child\'s guardian; not the instructor.');
        $this->assertSame(2, $this->stored(RegistrationMessage::class)->whereIn('registration_id', $this->stored(Registration::class)->where('session_id', $session->id)->select('id'))->count(), 'A session that names its host takes the thread, whatever its program\'s type: one message in each registration\'s.');
    }

    public function test_a_canceled_event_takes_no_message(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(10));
        $this->registered($session);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($session, 'The room flooded.'));

        $this->message($session, $admin)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');

        $this->assertSame(0, $this->sendNotices(), 'Nothing is sent.');
    }

    public function test_may_message_on_the_event_s_answer_is_what_the_send_answers_the_same_caller(): void
    {
        // Classes for everyone: a class for members is answered short to an instructor outside its audience, who
        // is told nothing of what it is to them once it is canceled or their reach has ended.
        [$session, $teacher] = $this->classForEveryone(3);
        $this->registered($session);
        [$canceled, $other] = $this->classForEveryone(5);
        $this->registered($canceled);
        $agree = function (Session $session, Person $person, bool $expected, string $what): void {
            [, $as] = $this->signedIn(person: $person);
            $may = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('yours.mayMessage');
            $sent = $this->message($session, $as)->getStatusCode();
            $this->assertSame([$expected, $expected], [$may, $sent === 200], $what.': the answer and the send agree.');
        };

        $agree($session, $teacher, true, 'The instructor of a live class');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The kiln room is closed.'));
        $agree($canceled, $other, false, 'A canceled class');
        $this->travelTo($this->app->make(SessionInstructors::class)->getAuthorizationEndsAt($this->fresh($session)->ends_at));
        $agree($session, $teacher, false, 'The instructor whose reach over the class has ended');
    }

    /**
     * A free class for everyone of a new program, some days from now, and a person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @return array{0: Session, 1: Person}
     */
    private function classForEveryone(int $days): array
    {
        $program = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));
        $session = $this->sessions->twoPriceClass($this->ground->area(), $this->category, $program, $this->at($days));
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);

        return [$session, $teacher];
    }
}
