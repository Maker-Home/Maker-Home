<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Http\Requests\Messages\ListMessagesRequest;
use App\Http\Requests\Messages\ListPersonMessagesRequest;
use App\Http\Requests\People\SendAdminMessageRequest;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\AdminMessageNotices;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\MessageRecords;
use App\Services\Registrations\RegistrationMessageNotices;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\Destination;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;
use App\Support\Notifications\Wording;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\Database\CountsStatements;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The one list of messages, a person's list beside it, and the read of one message: every message to a person, newest
 * first, its text by its read alone, listed by whoever may read every person's messages and by the person for their own
 * (MSG-8, ADM-2, EVT-46, W-142).
 */
final class ListMessagesTest extends AttendanceTestCase
{
    use CountsStatements;

    /** The permissions of an admin who reads every message. */
    private const array READER = [Permission::MessagesMessageView, Permission::MembersPersonView];

    private InstalledPlugin $transport;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $outbox);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $abilities = ['carriesEmail', 'carriesChat', 'postsToDestinations'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->transport = $this->enable($name);
    }

    public function test_each_row_names_its_recipient_source_writer_and_subject_and_no_address_or_text(): void
    {
        ['student' => $student, 'teacher' => $teacher, 'admin' => $admin, 'registration' => $registration] = $this->world();
        [, $as] = $this->signedIn(self::READER);

        $rows = (array) $this->list('?personId='.$student->public_id, $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json('items');

        $bySource = [];
        foreach ($rows as $row) {
            $this->assertSame($student->public_id, $row['person']['id']);
            $this->assertArrayNotHasKey('address', $row);
            $this->assertArrayNotHasKey('body', $row, 'A row carries no text.');
            $bySource[$row['source']] = $row;
        }
        ksort($bySource);
        $this->assertSame(['admin', 'instructor', 'system'], array_keys($bySource));
        $this->assertSame([$admin->public_id, null], [$bySource['admin']['from']['id'] ?? null, $bySource['admin']['sender']]);
        $this->assertSame([$teacher->public_id, $registration->public_id], [$bySource['instructor']['from']['id'] ?? null, $bySource['instructor']['registrationId']]);
        $this->assertSame([null, null, null], [$bySource['system']['from'], $bySource['system']['fromIntegrationKey'], $bySource['system']['registrationId']]);
        $this->assertSame('About '.$student->display_name, $bySource['system']['subject']);
    }

    public function test_each_filter_keeps_only_its_rows(): void
    {
        ['student' => $student] = $this->world();
        [, $as] = $this->signedIn(self::READER);
        $of = fn (string $query): array => (array) $this->list($query, $as)->assertStatus(200)->json('items');
        $mine = '?personId='.$student->public_id;

        $this->assertSame(['admin'], array_values(array_unique(array_column($of($mine.'&source=admin'), 'source'))));
        $this->assertSame(['admin', 'system'], $this->sorted(array_column($of($mine.'&source=admin,system'), 'source')));
        $this->assertSame(['email'], array_values(array_unique(array_column($of($mine.'&channel=email'), 'channel'))));
        $this->assertSame(['sent'], array_values(array_unique(array_column($of($mine.'&state=sent'), 'state'))));
        $this->assertSame([], $of($mine.'&state=failed'));
        $this->assertSame([], $of($mine.'&createdFrom='.urlencode(now()->addDay()->toIso8601String())));
        $this->assertNotSame([], $of($mine.'&createdPreset=last7Days'));
        $found = $of('?search='.urlencode($student->display_name));
        $this->assertNotSame([], $found);
        $this->assertSame([$student->public_id], array_values(array_unique(array_map(static fn (array $row): string => $row['person']['id'], $found))), 'A search keeps the messages to whom the words name.');
    }

    public function test_a_caller_without_the_permission_is_refused_and_a_person_lists_and_reads_their_own(): void
    {
        ['student' => $student] = $this->world();
        [, $stranger] = $this->signedIn([Permission::MembersPersonView]);
        [, $own] = $this->signedIn(person: $student);

        $this->list('', $stranger)->assertStatus(403)->assertJsonPath('error.permission', Permission::MessagesMessageView->value);
        $theirs = (array) $this->callOperation('GET', '/api/v1/people/'.$student->public_id.'/messages?source=admin', headers: $own)->assertStatus(200)->json('items');
        $this->assertNotSame([], $theirs);
        $this->assertSame(['admin'], array_values(array_unique(array_column($theirs, 'source'))));
        $this->callOperation('GET', '/api/v1/messages/'.$theirs[0]['id'], headers: $own)->assertStatus(200)->assertJsonPath('body', fn (string $body): bool => str_ends_with($body, 'Your badge is ready.'));
    }

    public function test_a_read_gives_the_text_and_the_registration_and_answers_another_s_message_and_a_post_as_an_id_of_none(): void
    {
        ['teacher' => $teacher, 'registration' => $registration] = $this->world();
        [, $as] = $this->signedIn(self::READER);
        $toTeacher = $this->stored(Message::class)->where('person_id', $teacher->id)->where('notification_key', RegistrationMessageNotices::FROM_STUDENT)->orderBy('id')->firstOrFail();

        $this->read($toTeacher->public_id, $as)->assertStatus(200)->assertJsonPath('source', 'student')
            ->assertJsonPath('registrationId', $registration->public_id)->assertJsonPath('body', fn (string $body): bool => str_contains($body, 'Do I bring my own glasses?'));
        [, $other] = $this->signedIn();
        $none = $this->read($this->unknownId()->value, $other);
        $theirs = $this->read($toTeacher->public_id, $other);
        $this->assertSame([$none->status(), $none->json('error.code')], [$theirs->status(), $theirs->json('error.code')], 'Another person\'s message is answered as one that does not exist.');
        $post = $this->placePost();
        $missing = $this->read($this->unknownId()->value, $as);
        $placed = $this->read($post->public_id, $as);
        $this->assertSame([$missing->status(), $missing->json('error.code')], [$placed->status(), $placed->json('error.code')], 'A post to a destination is no message to a person.');
    }

    public function test_a_page_of_four_messages_to_four_people_costs_the_statements_of_one(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $this->notify($this->people->person());
        // The list is newest first, so the page holds the test's own messages alone.
        $page = fn (int $limit): \Closure => fn (): mixed => $this->list('?limit='.$limit, $as)->assertStatus(200);
        $page(1)()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page(1));
        foreach (range(2, 4) as $number) {
            $this->notify($this->people->person());
        }

        $this->assertCount(4, array_unique(array_column(array_column((array) $page(4)()->json('items'), 'person'), 'id')), 'Four messages, each to a person of their own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    /**
     * A class with a student and its teacher, the student's question and the teacher's answer, a message an admin
     * wrote to the student under their own name and a notice of the system to the student, each delivered.
     *
     * @return array{student: Person, teacher: Person, admin: Person, registration: Registration}
     */
    private function world(): array
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $student = $this->member(null);
        $registration = $this->registered($session, $student);
        [, $asStudent] = $this->signedIn(person: $student);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        foreach ([[$asStudent, 'Do I bring my own glasses?'], [$asTeacher, 'Yes, bring them.']] as [$as, $text]) {
            $written = $this->callOperation('POST', '/api/v1/registrations/'.$registration->public_id.'/messages', ['text' => $text], [...$as, 'Idempotency-Key' => 'message-'.self::idempotencyKey()])->assertStatus(201)->json('id');
            $this->asJob(fn (): bool => $this->app->make(RegistrationMessageNotices::class)->send($written));
        }
        [$admin, $asAdmin] = $this->signedIn([Permission::MembersAdminMessageCreate, Permission::MembersPersonView]);
        $this->app->forgetInstance(SendAdminMessageRequest::class);
        $written = $this->callOperation('POST', '/api/v1/people/'.$student->public_id.'/adminMessages', ['text' => 'Your badge is ready.', 'sentAs' => 'admin'], [...$asAdmin, 'Idempotency-Key' => 'adminMessage-'.self::idempotencyKey()])->assertStatus(201)->json('id');
        $this->asJob(fn (): bool => $this->app->make(AdminMessageNotices::class)->send($written));
        $this->notify($student);

        return ['student' => $student, 'teacher' => $teacher, 'admin' => $admin, 'registration' => $registration];
    }

    /**
     * A notice of the system to a person, of a type of its own, delivered.
     *
     * @param  Person  $person  The person.
     */
    private function notify(Person $person): void
    {
        $entry = new NotificationEntry(
            key: 'test.listed'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::MembershipAndAccount,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('About {name}', 'Hello {name}.')],
            samples: ['name' => 'Sample Person'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);
        $this->asJob(function () use ($entry, $person): bool {
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name]), 'listed-'.$this->unknownId()->value);

            return true;
        });
    }

    /**
     * A post recorded to a destination, which belongs to nobody.
     */
    private function placePost(): Message
    {
        $destination = new TransportDestination($this->transport->id, 'sample-channel');

        return $this->actors->actingAs(FakeActorContext::person(), fn (): Message => DB::transaction(fn (): Message => $this->app->make(MessageRecords::class)->record(
            'test.post',
            Recipient::destination($destination),
            Channel::ChatChannel,
            new Destination(null, $destination->destination, (int) $this->transport->recordId),
            [],
            'post-'.$this->unknownId()->value,
        )));
    }

    /**
     * Run some work as a queued job does.
     *
     * @param  \Closure(): bool  $work  The work.
     */
    private function asJob(\Closure $work): void
    {
        $this->actors->actingAs(FakeActorContext::job('queuedJob:notifications'), $work);
    }

    /**
     * The values, sorted, each once.
     *
     * @param  list<string>  $values  The values.
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    /**
     * List every message.
     *
     * @param  string  $query  The query, with its question mark, or empty.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function list(string $query, array $as): TestResponse
    {
        $response = $this->callOperation('GET', '/api/v1/messages'.$query, headers: $as);
        $this->app->forgetInstance(ListMessagesRequest::class);
        $this->app->forgetInstance(ListPersonMessagesRequest::class);

        return $response;
    }

    /**
     * Read one message.
     *
     * @param  string  $messageId  Its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(string $messageId, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/messages/'.$messageId, headers: $as);
    }
}
