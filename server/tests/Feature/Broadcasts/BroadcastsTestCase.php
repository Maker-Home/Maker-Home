<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Http\Requests\Broadcasts\ChangeBroadcastRequest;
use App\Http\Requests\Broadcasts\CreateBroadcastRequest;
use App\Http\Requests\Broadcasts\ListBroadcastsRequest;
use App\Http\Requests\Broadcasts\PreviewBroadcastRequest;
use App\Http\Requests\Broadcasts\SendBroadcastRequest;
use App\Http\Requests\Broadcasts\SendBroadcastTestRequest;
use App\Http\Requests\PagedListRequest;
use App\Jobs\Broadcasts\SendBroadcastMessage;
use App\Models\Broadcasts\Broadcast;
use App\Models\MailingLists\MailingList;
use App\Models\Notifications\Message;
use App\Models\Notifications\TextConsent;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Broadcasts\BroadcastSending;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\QueuedJobTries;
use App\Services\Notifications\TextConsentBook;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Broadcasts\BroadcastSendRun;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\SharedPlace;
use App\Support\People\DetailsChange;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\BroadcastFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\MailingLists\MailingListsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\Notifications\RecordingTransport;

/**
 * The base of the broadcasts part's integration and operation tests, on the mailing lists part's base: real
 * callers, the real permission function over real roles, real lists and links, and the moment set to noon
 * in the decent hours. One message transport of the test's own carries email, text and posts to shared
 * places, and keeps what it carried in the outbox, so nothing leaves the machine. The organization's
 * postal address is set.
 */
abstract class BroadcastsTestCase extends MailingListsTestCase
{
    /** The organization's postal address every email of a broadcast ends with. */
    protected const string POSTAL = "12 Sample Street\nSample Town";

    /** The permissions of an admin who writes, sends and reads broadcasts. */
    protected const array ADMIN = [Permission::MessagesBroadcastView, Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesBroadcastPreview, Permission::MessagesBroadcastSendTest, Permission::MessagesMessageTransportView, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend];

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateBroadcastRequest::class, ChangeBroadcastRequest::class, ListBroadcastsRequest::class, PreviewBroadcastRequest::class, SendBroadcastRequest::class, SendBroadcastTestRequest::class, PagedListRequest::class];

    protected BroadcastFixture $broadcasts;

    protected TestPluginFolders $folders;

    protected InstalledPlugin $transport;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(12, 0));
        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, self::POSTAL);
        $this->folders = new TestPluginFolders;
        $this->transport = $this->placeTransport(['carriesEmail', 'carriesText', 'carriesChat', 'toSharedPlace']);
        $this->broadcasts = $this->app->make(BroadcastFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the part's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Place a message transport of the test's own, alone in the folders read, and put it in use.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     */
    protected function placeTransport(array $abilities): InstalledPlugin
    {
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $installed = $plugin->name() === $name ? $plugin : $installed;
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = DB::transaction(static fn (): mixed => $administration->changeState($installed, PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * A shared place at the test's transport.
     *
     * @param  string  $place  Its name.
     */
    protected function place(string $place = 'sample-channel'): SharedPlace
    {
        return new SharedPlace($this->transport->id, $place);
    }

    /**
     * Run the pace of the sends once, as the scheduler's tick does, as the system.
     */
    protected function tick(): BroadcastSendRun
    {
        $run = $this->actors->actingAs(FakeActorContext::job('scheduledJob:broadcasts.sendDue'), fn (): mixed => $this->app->make(BroadcastSending::class)->run());
        $this->assertInstanceOf(BroadcastSendRun::class, $run);

        return $run;
    }

    /**
     * Run each queued job that hands a message of one broadcast over, as a worker would, and take it off the
     * queue; one that asks to be tried again is put back on it, and counted.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  bool  $lastTry  Whether each is on its last try, so one that cannot go now is given up.
     * @return array{run: int, again: int}
     */
    protected function work(Broadcast $broadcast, bool $lastTry = false): array
    {
        $run = 0;
        $again = 0;
        $ours = (new Message)->newQuery()->where('broadcast_id', $broadcast->id)->pluck('public_id')->all();
        foreach (DB::table('jobs')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendBroadcastMessage::class]]) : null;
            if (! $job instanceof SendBroadcastMessage || ! in_array($job->messageId, $ours, true)) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $tries = $this->app->make(QueuedJobTries::class);
            $tries->start($lastTry ? 5 : 1, 5);
            try {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sendBroadcastMessage'), function () use ($job): bool {
                    $this->app->call([$job, 'handle']);

                    return true;
                });
                $run++;
            } catch (MessageNotYetSent) {
                // As the queue does, the job is put back to be tried again.
                DB::table('jobs')->insert(['queue' => $row->queue, 'payload' => $row->payload, 'attempts' => 0, 'reserved_at' => null, 'available_at' => $row->available_at, 'created_at' => $row->created_at]);
                $again++;
            } finally {
                $tries->ended();
            }
        }

        return ['run' => $run, 'again' => $again];
    }

    /**
     * The messages of a broadcast's send, tests left out, the first recorded first.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return list<Message>
     */
    protected function messagesOf(Broadcast $broadcast): array
    {
        return array_values((new Message)->newQuery()->where('broadcast_id', $broadcast->id)->where('test', false)->orderBy('id')->get()->all());
    }

    /**
     * What the transport carried, as channel and destination, in the order it carried them.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function carried(): array
    {
        return array_map(static fn (array $carried): array => [$carried['message']->channel->value, (string) ($carried['message']->to->address ?? $carried['message']->to->place)], $this->outbox->carried);
    }

    /**
     * Give a person a confirmed number for messages and, unless asked not to, their consent to texts at it.
     *
     * @param  Person  $person  The person.
     * @param  bool  $consents  Whether they agree to texts at it; false leaves the number confirmed alone.
     * @return string The number, in its international form.
     */
    protected function textable(Person $person, bool $consents = true): string
    {
        $number = sprintf('+1555%03d%04d', random_int(100, 999), random_int(0, 9999));
        $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesPhone: true, phone: $number));
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person): bool {
            $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'phone')->where('for_messages', true)->firstOrFail();
            $point->confirmed_at = CarbonImmutable::now()->utc();
            $point->save();

            return true;
        }));
        if (! $consents) {
            return $number;
        }
        $book = $this->app->make(TextConsentBook::class);
        $consent = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $book->give($person, $number, $book->wordingVersion(), NotificationTextConsentPlace::Portal)));
        $this->assertInstanceOf(TextConsent::class, $consent);

        return $number;
    }

    /**
     * A person signed in who may read broadcasts, and send them only to one list, by a role held under a limit
     * to that list.
     *
     * @param  MailingList  $list  The list.
     * @return array{0: Person, 1: array<string, string>} The person and their headers.
     */
    protected function limitedSender(MailingList $list): array
    {
        [$sender, $as] = $this->signedIn([Permission::MessagesBroadcastView]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Messages ? Level::Edit : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Sender '.$this->unknownId()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(Role::class, $role);
        $this->app->make(RoleGrantService::class)->give($sender, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::MailingList, $list->public_id));

        return [$sender, $as];
    }

    /**
     * Make a broadcast through the operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $body  The broadcast.
     * @return TestResponse<Response>
     */
    protected function createBroadcast(array $as, array $body): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/broadcasts', $body, [...$as, 'Idempotency-Key' => 'broadcast-'.$this->unknownId()->value]);
    }
}
