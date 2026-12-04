<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\IncomingReply;
use App\Contracts\Capabilities\MessageRepliesOfPlugins;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRecords;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Events\Event;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Registrations\RegistrationMessageNotices;
use App\Services\Registrations\RegistrationReplies;
use App\Support\Registrations\RegistrationSettings;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;
use Tests\Support\TableText;

/**
 * Messaging the instructor (docs/design.md EVT-46, W-136): one thread on a registration between its person's
 * side and the instructors named on its class, kept by the system. A message from the person's side reaches
 * every instructor named, and an instructor's answer the person and their guardian, through the transports on
 * the channels each chose, with neither side given the other's address; a reply to a notice through a
 * transport that receives replies is placed in the thread as its recipient's own, and nothing else is. The
 * person's side writes until a set time after the class's last meeting, and an instructor too, whatever the
 * roster's reach; a writer and a class each have a number an hour. Who each message went to is given to an
 * admin alone.
 */
final class RegistrationMessagesTest extends AttendanceTestCase
{
    private const string FRONTEND = 'https://members.example.org';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
    }

    public function test_a_member_s_message_reaches_both_instructors_and_an_instructor_s_answer_reaches_the_person_and_a_guardian(): void
    {
        $outbox = $this->recordingTransport();
        $event = $this->twoPriceClass(0, 0, 0);
        [$first, $second] = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($event, [$first, $second]);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(14);
        $registration = $this->registrations->registered($event, $child, [], $guardian)->registrations[0];
        [, $asGuardian] = $this->signedIn(person: $guardian);

        $written = $this->send($registration, $asGuardian, 'Does my child need safety glasses?')->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('writtenAs', 'guardian')->assertJsonPath('arrivedBy', 'portal')->json('id');
        $this->noticesOf($written);

        $toInstructors = $this->stored(Message::class)->where('origin', $written)->where('notification_key', RegistrationMessageNotices::FROM_STUDENT)->pluck('person_id')->all();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_values(array_unique($toInstructors)), 'Both instructors are told, and nobody else.');
        $this->assertNotSame([], $outbox->carried, 'A transport carried them.');
        [, $asTeacher] = $this->signedIn(person: $first);
        $answer = $this->send($registration, $asTeacher, 'Yes, bring a pair.')->assertStatus(201)->assertJsonPath('writtenAs', 'instructor')->json('id');
        $this->noticesOf($answer);
        $toPersonSide = $this->stored(Message::class)->where('origin', $answer)->where('notification_key', RegistrationMessageNotices::FROM_INSTRUCTOR)->pluck('person_id')->all();
        $this->assertEqualsCanonicalizing([$child->id, $guardian->id], array_values(array_unique($toPersonSide)), 'The person and their guardian are told; the instructor who wrote is not.');
        $thread = (array) $this->thread($registration, $asGuardian)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json('items');
        $this->assertSame([$answer, $written], array_column($thread, 'id'), 'Newest first.');
        $this->assertArrayNotHasKey('deliveries', $thread[0], 'The person\'s side is not told where it went.');
    }

    public function test_a_reply_to_a_notice_is_placed_as_its_recipient_s_and_one_from_another_sender_an_unknown_reference_or_a_program_is_not(): void
    {
        $this->recordingTransport();
        [$registration, , $teacher, $asPerson] = $this->taughtClass();
        $written = $this->send($registration, $asPerson, 'Can I come late?')->assertStatus(201)->json('id');
        $this->noticesOf($written);
        $notice = $this->stored(Message::class)->where('origin', $written)->where('person_id', $teacher->id)->whereNotNull('outside_message_ref')->firstOrFail();
        $replies = $this->app->make(MessageRepliesOfPlugins::class)->forPlugin((int) $notice->plugin_id);
        $reply = static fn (?string $reference, string $from, bool $automatic = false): IncomingReply => new IncomingReply($reference, $from, "Yes, come when you can.\n", 2, $automatic, new \DateTimeImmutable);

        $taken = [
            $replies->take($reply('no-such-message', (string) $notice->address)),
            $replies->take($reply((string) $notice->outside_message_ref, 'someone-else@example.org')),
            $replies->take($reply((string) $notice->outside_message_ref, (string) $notice->address, true)),
            $replies->take($reply(null, (string) $notice->address)),
        ];
        $taken[] = $this->app->make(MessageRepliesOfPlugins::class)->forPlugin((int) $this->plugin->recordId)->take($reply((string) $notice->outside_message_ref, (string) $notice->address));
        $this->assertSame([false, false, false, false, false], array_map(static fn (object $one): bool => $one->placed, $taken), 'Another plugin\'s reply naming the same outside id finds nothing.');
        $this->assertSame([RegistrationReplies::NOT_PLACED, RegistrationReplies::NOT_PLACED, null, RegistrationReplies::NOT_IN_THREAD, RegistrationReplies::NOT_PLACED], array_map(static fn (object $one): ?string => $one->words, $taken));
        $this->assertSame(1, $this->stored(RegistrationMessage::class)->where('registration_id', $registration->id)->count(), 'Nothing was placed.');

        $placed = $replies->take($reply((string) $notice->outside_message_ref, (string) $notice->address));

        $this->assertTrue($placed->placed);
        $row = $this->stored(RegistrationMessage::class)->where('registration_id', $registration->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(['instructor', 'reply', $teacher->id, $notice->id, 'Yes, come when you can.', 2], [$row->written_as->value, $row->arrived_by->value, $row->written_by_person_id, $row->in_reply_to_message_id, $row->text, $row->attachments_dropped]);
    }

    public function test_the_link_that_manages_a_registration_writes_and_reads_its_thread_and_is_given_no_instructor_s_name(): void
    {
        [$registration, , $teacher] = $this->taughtClass();
        DB::transaction(function () use ($registration): void {
            $this->stored(Registration::class)->whereKey($registration->id)->sole()->fill(['reason' => 'Registered by phone.'])->save();
        });
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $this->send($registration, $asTeacher, 'See you on the day.')->assertStatus(201);
        $secret = $this->actors->actingAs(FakeActorContext::job('queuedJob:registrations'), fn (): mixed => $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::ManageRegistration, $registration->public_id));
        $this->assertIsString($secret);
        $link = ['Authorization' => 'Bearer '.$this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201)->json('token')];

        $this->send($registration, $link, 'Thank you.')->assertStatus(201)->assertJsonPath('writtenAs', 'student');
        $thread = (array) $this->thread($registration, $link)->assertStatus(200)->json('items');

        $this->assertSame(['student', 'instructor'], array_column($thread, 'writtenAs'));
        $this->assertStringNotContainsString($teacher->display_name, (string) json_encode($thread), 'The link is given no name of the instructor.');
    }

    public function test_a_writer_and_a_class_each_have_a_number_an_hour_on_the_portal_and_on_a_reply(): void
    {
        $this->settings->set('rateLimitRegistrationMessagePerHour', 2);
        $this->settings->set(RegistrationSettings::MESSAGES_PER_EVENT_PER_HOUR, 3);
        [$registration, $event, $teacher, $asPerson] = $this->taughtClass();
        $other = $this->registered($event);
        [, $asOther] = $this->signedIn(person: $this->stored(Person::class)->whereKey($other->person_id)->sole());

        $this->send($registration, $asPerson, 'One.')->assertStatus(201);
        $this->send($registration, $asPerson, 'Two.')->assertStatus(201);
        $this->send($registration, $asPerson, 'Three.')->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->send($other, $asOther, 'Mine.')->assertStatus(201);
        $this->send($other, $asOther, 'Mine again.')->assertStatus(429)->assertJsonPath('error.code', 'overLimit')->assertHeader('Retry-After');
        $replied = $this->app->make(MessageRepliesOfPlugins::class)->forPlugin((int) $this->plugin->recordId)->take(new IncomingReply('anything', 'nobody@example.org', 'Hello', 0, false, new \DateTimeImmutable));
        $this->assertFalse($replied->placed);
        $this->assertSame(3, $this->stored(RegistrationMessage::class)->whereIn('registration_id', [$registration->id, $other->id])->count());
        $this->travel(61)->minutes();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $this->send($registration, $asTeacher, 'Later.')->assertStatus(201);
    }

    public function test_a_repeat_under_the_same_key_writes_one_message(): void
    {
        [$registration, , , $asPerson] = $this->taughtClass();
        $key = 'message-'.$this->unknownId()->value;

        $first = $this->send($registration, $asPerson, 'Once.', $key)->assertStatus(201)->json('id');
        $again = $this->send($registration, $asPerson, 'Once.', $key)->assertStatus(201)->json('id');

        $this->assertSame($first, $again);
        $this->assertSame(1, $this->stored(RegistrationMessage::class)->where('registration_id', $registration->id)->count());
    }

    public function test_the_same_words_twice_in_a_day_are_both_delivered_and_no_kept_text_holds_a_reply_token(): void
    {
        $outbox = $this->recordingTransport();
        [$registration, , $teacher, $asPerson] = $this->taughtClass();

        $first = $this->send($registration, $asPerson, 'May I bring a friend to watch?')->assertStatus(201)->json('id');
        $this->noticesOf($first);
        $second = $this->send($registration, $asPerson, 'May I bring a friend to watch?')->assertStatus(201)->json('id');
        $this->noticesOf($second);

        $told = $this->stored(Message::class)->where('origin', $first)->where('person_id', $teacher->id)->count();
        $this->assertNotSame(0, $told);
        $this->assertSame($told, $this->stored(Message::class)->where('origin', $second)->where('person_id', $teacher->id)->count(), 'The second, alike to the first, is delivered as well.');
        $this->assertTrue(TableText::anyHolds(['messages'], 'May I bring a friend to watch?'), 'The kept text is where a token would be.');
        $tokens = array_values(array_filter(array_map(static fn (array $one): ?string => $one['message']->replyToken, $outbox->carried)));
        $this->assertNotSame([], $tokens, 'The notices carried reply tokens.');
        foreach ($tokens as $token) {
            $this->assertFalse(TableText::anyHolds(['messages', 'audit_sensitive_values'], $token), 'No kept text holds a reply token.');
        }
    }

    public function test_an_instructor_past_the_roster_s_reach_writes_until_the_window_closes_and_a_general_event_has_none(): void
    {
        [$registration, $event, $teacher, $asPerson] = $this->taughtClass();
        $last = $this->meetings($event)[0]->ends_at;
        $this->travelTo($last->addDays(10));
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $asTeacher)->assertStatus(403);
        $this->send($registration, $asTeacher, 'Here are the slides.')->assertStatus(201);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $asPerson)->assertStatus(200)->assertJsonPath('mayMessage', true);
        $this->travelTo($last->addDays(31));
        $this->send($registration, $asPerson, 'Too late.')->assertStatus(422)->assertJsonPath('error.code', 'messagingClosed');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $asPerson)->assertStatus(200)->assertJsonPath('mayMessage', false);
        $this->thread($registration, $this->signedIn(person: $teacher)[1])->assertStatus(403);
        $general = $this->eventWithAgeLines([], $this->at(3));
        $person = $this->member(null);
        $atGeneral = $this->registered($general, $person);
        $this->send($atGeneral, $this->signedIn(person: $person)[1], 'Hello?')->assertStatus(422)->assertJsonPath('error.code', 'messagingClosed');
    }

    public function test_where_a_message_went_is_given_to_an_admin_alone_and_no_notice_carries_an_address(): void
    {
        $outbox = $this->recordingTransport();
        [$registration, , $teacher, $asPerson, $person] = $this->taughtClass();
        $written = $this->send($registration, $asPerson, 'Is parking free?')->assertStatus(201)->json('id');
        $this->noticesOf($written);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $asAdmin] = $this->signedIn([Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMessageView]);

        $this->assertArrayNotHasKey('deliveries', (array) $this->thread($registration, $asTeacher)->assertStatus(200)->json('items.0'));
        $deliveries = (array) $this->thread($registration, $asAdmin)->assertStatus(200)->json('items.0.deliveries');
        $this->assertNotSame([], $deliveries);
        $this->assertContains($teacher->public_id, array_map(static fn (array $one): ?string => $one['recipient']['id'] ?? null, $deliveries));
        $fields = array_keys($deliveries[0]);
        sort($fields);
        $this->assertSame(['channel', 'recipient', 'sentAt', 'state'], $fields, 'A delivery names no address.');
        $addresses = array_filter([...$this->stored(Message::class)->where('origin', $written)->pluck('address')->all(), $this->emailOf($person)]);
        $this->assertNotSame([], $addresses);
        $carried = (string) json_encode(array_map(static fn (array $one): array => [$one['message']->subject, $one['message']->text], $outbox->carried));
        $kept = (string) json_encode($this->stored(Message::class)->where('origin', $written)->pluck('parameters')->all());
        foreach ($addresses as $address) {
            $this->assertStringNotContainsString((string) $address, $carried.$kept, 'No notice names an address of either side.');
        }
        [, $stranger] = $this->signedIn();
        $theirs = $this->send($registration, $stranger, 'Not mine.');
        $none = $this->callOperation('POST', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/messages', ['text' => 'Nobody.'], [...$stranger, 'Idempotency-Key' => 'message-'.$this->unknownId()->value]);
        $this->assertSame([$none->status(), $none->json('error.code')], [$theirs->status(), $theirs->json('error.code')], 'Another person\'s registration is answered as one that does not exist.');
        $this->assertSame(1, $this->stored(RegistrationMessage::class)->where('registration_id', $registration->id)->count());
    }

    public function test_the_roster_row_counts_the_messages_for_an_instructor(): void
    {
        [$registration, $event, $teacher, $asPerson] = $this->taughtClass();
        $this->send($registration, $asPerson, 'One question.')->assertStatus(201);
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $rows = (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $asTeacher)->assertStatus(200)->json('items');

        $this->assertSame(1, $rows[0]['messageCount'] ?? null);
        $this->assertIsString($rows[0]['lastMessageAt'] ?? null);
        $read = (array) $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id.'?include=messages', headers: $asPerson)->assertStatus(200)->json();
        $this->assertCount(1, $read['included']['messages']['items'] ?? []);
        $this->assertSame(1, $read['messageCount'], 'The registration counts its messages for whoever reads it.');
    }

    /**
     * A class two people teach, with a member registered and confirmed, signed in.
     *
     * @return array{0: Registration, 1: Event, 2: Person, 3: array<string, string>, 4: Person} The registration, the class, one instructor, the member's headers and the member.
     */
    private function taughtClass(): array
    {
        $event = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher, $this->people->withSignIn()]);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [, $as] = $this->signedIn(person: $person);

        return [$registration, $event, $teacher, $as, $person];
    }

    /**
     * A message transport that keeps what it carries and receives replies, placed as a plugin and switched on,
     * with the real notifier.
     */
    private function recordingTransport(): TransportOutbox
    {
        $outbox = new TransportOutbox;
        $this->app->instance(TransportOutbox::class, $outbox);
        $this->app->instance(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $abilities = ['carriesEmail', 'carriesChat', 'receivesReplies'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->enable($name);

        return $outbox;
    }

    /**
     * Send a message's notices, as its job does.
     *
     * @param  string  $messageId  The message's public id.
     */
    private function noticesOf(string $messageId): void
    {
        $this->app->forgetInstance(RegistrationMessageNotices::class);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:registrations'), fn (): bool => $this->app->make(RegistrationMessageNotices::class)->send($messageId));
    }

    /**
     * A person's own email address, as the notices reach it.
     *
     * @param  Person  $person  The person.
     */
    private function emailOf(Person $person): ?string
    {
        return $this->app->make(PersonRecords::class)->email($person)?->value;
    }

    /**
     * Write a message about a registration.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $text  What to say.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    private function send(Registration $registration, array $as, string $text, ?string $key = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/messages', ['text' => $text], [...$as, 'Idempotency-Key' => $key ?? 'message-'.$this->unknownId()->value]);
    }

    /**
     * Read a registration's thread.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function thread(Registration $registration, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id.'/messages', headers: $as);
    }
}
