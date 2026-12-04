<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\Notifications\DoNotSend;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\AdminMessageSentAs;
use App\Enums\People\NotWorkingReason;
use App\Http\Requests\People\SendAdminMessageRequest;
use App\Jobs\Notifications\SendAdminMessageNotice;
use App\Models\Notifications\AdminMessage;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\AdminMessageNotices;
use App\Services\Notifications\AdminMessages;
use App\Services\Notifications\CatalogueNotifier;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\AdminMessageSettings;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * An admin messages a person from the Messages section of their page (docs/design.md ADM-2, MSG-8, W-141):
 * the message is kept with who wrote it, as a person or a key, whom it was sent as and the sender the person
 * was shown, and the person is told by the notification `person.messageFromAdmin` on the channels they chose,
 * naming that sender and carrying no address; its deliveries are the messages of its origin, read in the one
 * list of messages, each naming who it is from. A person no channel reaches is refused and nothing is kept. A
 * repeat under one key writes once; the same words twice in a day are two messages, each delivered. The
 * Membership and Board member starting roles hold the one permission and Communications not. A merge moves
 * the messages to and by the person merged to the person kept (MEM-14).
 */
final class AdminMessagesTest extends KeyActsTestCase
{
    /** The permissions an admin of these tests holds. */
    private const array ADMIN = [Permission::MembersAdminMessageCreate, Permission::MembersPersonView, Permission::MessagesMessageView];

    private TestPluginFolders $folders;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendAdminMessageNotice::class]);
        $this->folders = new TestPluginFolders;
    }

    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [SendAdminMessageRequest::class];
    }

    public function test_a_message_sent_as_the_organization_names_the_general_sender_and_no_address(): void
    {
        $outbox = $this->recordingTransport();
        $person = $this->people->withSignIn();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $words = $this->app->make(SettingsReader::class)->text(AdminMessageSettings::SENDER_NAME);
        $this->assertSame(AdminMessageSettings::DEFAULT_SENDER_NAME, $words, 'The general sender starts as its default.');

        $written = $this->send($person, $as, 'Your locker is ready.', sentAs: 'organization')->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('personId', $person->public_id)->assertJsonPath('writtenBy.id', $admin->public_id)->assertJsonPath('text', 'Your locker is ready.')
            ->assertJsonPath('sentAs', 'organization')->assertJsonPath('senderShown', $words)->json('id');
        Queue::assertPushed(SendAdminMessageNotice::class, static fn (SendAdminMessageNotice $job): bool => $job->messageId === $written);
        $this->noticeOf($written);

        $row = $this->stored(AdminMessage::class)->where('public_id', $written)->sole();
        $this->assertSame([$person->id, $admin->id, null, 'Your locker is ready.', AdminMessageSentAs::Organization, $words], [$row->person_id, $row->written_by_person_id, $row->written_by_integration_key_id, $row->text, $row->sent_as, $row->sender_shown]);
        $sent = $this->stored(Message::class)->where('origin', $written)->get();
        $this->assertSame([[AdminMessageNotices::KEY, $person->id]], $sent->map(static fn (Message $message): array => [$message->notification_key, $message->person_id])->unique()->values()->all(), 'The person alone is told, once a channel.');
        $carried = (string) json_encode($outbox->carried);
        $this->assertStringContainsString($words.' wrote to you', $carried, 'The notice names the general sender.');
        $this->assertStringNotContainsString($admin->display_name, $carried, 'It does not name the admin.');
        $this->assertStringNotContainsString((string) $this->app->make(PersonRecords::class)->email($admin)?->value, $carried, 'It carries no address of the sender.');
        $listed = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/messages?source=admin', headers: $as)->assertStatus(200)->json('items');
        $this->assertSame($sent->pluck('public_id')->sortDesc()->values()->all(), array_column($listed, 'id'), 'Its deliveries are the person\'s messages from an admin.');
        $this->assertSame([[null, $words, 'admin']], array_values(array_unique(array_map(static fn (array $item): array => [$item['from'], $item['sender'], $item['source']], $listed), SORT_REGULAR)), 'Each names the general sender, and nobody.');
    }

    public function test_a_message_sent_as_the_admin_names_the_admin(): void
    {
        $outbox = $this->recordingTransport();
        $person = $this->people->withSignIn();
        [$admin, $as] = $this->signedIn(self::ADMIN);

        $written = $this->send($person, $as, 'See you at the open house.', sentAs: 'admin')->assertStatus(201)
            ->assertJsonPath('sentAs', 'admin')->assertJsonPath('senderShown', $admin->display_name)->json('id');
        $this->noticeOf($written);

        $this->assertStringContainsString($admin->display_name.' wrote to you', (string) json_encode($outbox->carried), 'The notice names the admin.');
        $listed = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/messages?source=admin', headers: $as)->assertStatus(200)->json('items');
        $this->assertNotSame([], $listed);
        $this->assertSame([[$admin->public_id, null]], array_values(array_unique(array_map(static fn (array $item): array => [$item['from']['id'] ?? null, $item['sender']], $listed), SORT_REGULAR)), 'Each names the admin who wrote it.');
    }

    public function test_a_key_writes_as_the_key_and_the_record_s_audit_entry_names_the_key_and_the_operation(): void
    {
        $made = $this->key([Permission::MembersAdminMessageCreate, Permission::MembersPersonView]);
        $person = $this->people->withSignIn();

        $written = $this->send($person, $this->headersOf($made), sentAs: 'admin')->assertStatus(201)->assertJsonPath('writtenBy', null)
            ->assertJsonPath('writtenByIntegrationKey.id', $made->key->public_id)->assertJsonPath('senderShown', AdminMessages::AN_ADMIN)->json('id');

        $row = $this->stored(AdminMessage::class)->where('public_id', $written)->sole();
        $this->assertSame([null, $made->key->id], [$row->written_by_person_id, $row->written_by_integration_key_id]);
        $this->assertActorIsTheKey($written, $made);
        $this->assertSame('sendAdminMessage', DB::table('audit_entries')->where('record_public_id', $written)->value('operation_id'));
    }

    public function test_a_person_no_channel_reaches_is_refused_and_nothing_is_kept(): void
    {
        $person = $this->people->withSignIn();
        $address = (string) $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->assertNotSame('', $address, 'The person has an address, listed below.');
        $this->asSomeone(fn (): bool => DB::transaction(fn (): bool => $this->app->make(DoNotSend::class)->add($address, NotWorkingReason::Bounced, null)));
        [, $as] = $this->signedIn(self::ADMIN);

        $this->send($person, $as)->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');

        $this->assertSame(0, $this->stored(AdminMessage::class)->where('person_id', $person->id)->count());
        Queue::assertNotPushed(SendAdminMessageNotice::class);
    }

    public function test_a_repeat_under_one_key_writes_once_and_the_same_words_twice_in_a_day_are_both_delivered(): void
    {
        $this->recordingTransport();
        $person = $this->people->withSignIn();
        [, $as] = $this->signedIn(self::ADMIN);
        $key = 'adminMessage-'.bin2hex(random_bytes(8));

        $first = $this->send($person, $as, 'See you Saturday.', $key)->assertStatus(201)->json('id');
        $this->assertSame($first, $this->send($person, $as, 'See you Saturday.', $key)->assertStatus(201)->json('id'));
        $second = $this->send($person, $as, 'See you Saturday.')->assertStatus(201)->json('id');
        $this->noticeOf($first);
        $this->noticeOf($second);

        $this->assertSame(2, $this->stored(AdminMessage::class)->where('person_id', $person->id)->count(), 'Each message is kept.');
        $firstSent = $this->stored(Message::class)->where('origin', $first)->count();
        $this->assertNotSame(0, $firstSent, 'The first told the person.');
        $this->assertSame($firstSent, $this->stored(Message::class)->where('origin', $second)->count(), 'The second, alike to it, told them as well.');
    }

    public function test_the_membership_and_board_member_roles_hold_the_permission_communications_not_and_nobody_a_second(): void
    {
        $roles = [];
        foreach (StartingRoles::all() as $role) {
            $roles[$role->name] = array_map(static fn (Permission $permission): string => $permission->value, $role->permissions);
        }

        foreach ([StartingRoles::MEMBERSHIP, StartingRoles::BOARD] as $name) {
            $this->assertContains(Permission::MembersAdminMessageCreate->value, $roles[$name], $name);
        }
        $this->assertNotContains(Permission::MembersAdminMessageCreate->value, $roles['Communications']);
        $this->assertNotContains('members.adminMessage.view', array_map(static fn (Permission $permission): string => $permission->value, Permission::cases()), 'A message an admin wrote is read where every message is.');
    }

    public function test_a_merge_moves_the_messages_to_and_by_the_merged_person_to_the_person_kept(): void
    {
        $merged = $this->people->person();
        $kept = $this->people->person();
        [, $as] = $this->signedIn(self::ADMIN, $merged);
        $to = $this->send($merged, $this->signedIn(self::ADMIN)[1])->assertStatus(201)->json('id');
        $by = $this->send($this->people->withSignIn(), $as)->assertStatus(201)->json('id');

        $this->assertInstanceOf(Person::class, $this->asSomeone(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged)));

        $this->assertSame($kept->id, $this->stored(AdminMessage::class)->where('public_id', $to)->sole()->person_id, 'The message to the merged person is the kept person\'s.');
        $this->assertSame($kept->id, $this->stored(AdminMessage::class)->where('public_id', $by)->sole()->written_by_person_id, 'The message the merged person wrote names the kept person.');
        $this->assertSame(0, $this->stored(AdminMessage::class)->where('person_id', $merged->id)->orWhere('written_by_person_id', $merged->id)->count());
    }

    /**
     * Send a message to a person.
     *
     * @param  Person  $person  Whom.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $text  What to say.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @param  string  $sentAs  Whom it is sent as.
     * @return TestResponse<Response>
     */
    private function send(Person $person, array $as, string $text = 'Please come by the front desk.', ?string $key = null, string $sentAs = 'organization'): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/adminMessages', ['text' => $text, 'sentAs' => $sentAs], [...$as, 'Idempotency-Key' => $key ?? 'adminMessage-'.bin2hex(random_bytes(8))]);
    }

    /**
     * Send a message's notice, as its job does.
     *
     * @param  string  $messageId  The message's public id.
     */
    private function noticeOf(string $messageId): void
    {
        $this->app->forgetInstance(AdminMessageNotices::class);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:notifications'), fn (): bool => $this->app->make(AdminMessageNotices::class)->send($messageId));
    }

    /**
     * A message transport that keeps what it carries, placed as a plugin and switched on, with the real
     * notifier.
     */
    private function recordingTransport(): TransportOutbox
    {
        $outbox = new TransportOutbox;
        $this->app->instance(TransportOutbox::class, $outbox);
        $this->app->instance(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $abilities = ['carriesEmail', 'carriesChat'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $installed = $plugin->name() === $name ? $plugin : $installed;
        }
        $this->assertInstanceOf(InstalledPlugin::class, $installed);
        $administration = $this->app->make(PluginAdministration::class);
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($installed, PluginState::InUse)));

        return $outbox;
    }

    /**
     * Run some work as a person of the test's own.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return T
     */
    private function asSomeone(\Closure $work): mixed
    {
        return $this->actors->actingAs(FakeActorContext::person(), $work);
    }

    /**
     * The headers of a key that calls alone.
     *
     * @param  MadeKey  $made  The key.
     * @return array<string, string>
     */
    private function headersOf(MadeKey $made): array
    {
        return ['MH-Integration-Key' => $made->text->text()];
    }
}
