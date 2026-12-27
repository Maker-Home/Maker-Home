<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\HookAnnouncer;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\Notifications\NotificationReason;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\LinkedBy;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\People\SignInAddressResult;
use App\Http\Requests\ChatAccounts\SetPersonChatAccountRequest;
use App\Http\Requests\Messages\ChangeNotificationRequest;
use App\Http\Requests\Messages\ListNotificationsRequest;
use App\Http\Requests\Messages\PreviewNotificationRequest;
use App\Http\Requests\Messages\ReadNotificationNeighborsRequest;
use App\Http\Requests\Messages\SendNotificationTestRequest;
use App\Http\Requests\PagedListRequest;
use App\Listeners\Notifications\SendHookNotifications;
use App\Models\Notifications\Message;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Api\Caller;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MemoryLogger;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;
use Tests\Support\StaticSettings;

/**
 * The base of the notifications part's integration and operation tests: a person acting, hooks recorded, every setting
 * at its default as values a test can change, callers named by bearer token, the part's own permission fake,
 * reauthentications given, a log kept in memory, and message transports placed as plugin folders of the test's own,
 * found by the real registry and keeping what they carry in one outbox.
 */
abstract class NotificationsTestCase extends ApiTestCase
{
    protected FakeActorContext $actors;

    protected RecordingHookAnnouncer $hooks;

    protected StaticSettings $settings;

    protected ScriptedCallerIdentifier $callers;

    protected NotificationsPermissions $permissions;

    protected ScriptedReauthentications $reauthentications;

    protected PublicIdGenerator $ids;

    protected PersonFixture $people;

    protected TransportOutbox $outbox;

    protected MemoryLogger $log;

    protected TestPluginFolders $folders;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->swap(ActorContext::class, $this->actors);
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->swap(HookAnnouncer::class, $this->hooks);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        // Every amount is in the organization's one currency, the run's, as the lines other tests leave are.
        $values[SystemSettings::ORGANIZATION_CURRENCY] = self::RUN_CURRENCY;
        $this->settings = new StaticSettings($values);
        $this->swap(SettingsReader::class, $this->settings);
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new NotificationsPermissions;
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->swap(Authorizer::class, $this->permissions);
        $this->swap(ReauthenticationVerifier::class, $this->reauthentications);
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
        $this->folders = new TestPluginFolders;
        $this->readFolders();
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->people = $this->app->make(PersonFixture::class);
    }

    /**
     * Call an operation, as the base class does, then forget the form request the call bound and put
     * back the person acting for the fixtures.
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
        foreach ([PagedListRequest::class, ListNotificationsRequest::class, ReadNotificationNeighborsRequest::class, ChangeNotificationRequest::class, PreviewNotificationRequest::class, SendNotificationTestRequest::class, SetPersonChatAccountRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A person on file, signed in with a token of the given scope and holding the permissions given;
     * the token is the person's id.
     *
     * @param  list<Permission>  $permissions  What they hold.
     * @param  TokenScope  $scope  The token's scope.
     * @param  ?Person  $person  Who; a new adult when null.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function signedIn(array $permissions = [], TokenScope $scope = TokenScope::Everything, ?Person $person = null): array
    {
        $person ??= $this->people->person();
        $personId = $person->publicId();
        $this->callers->accept($personId->value, new Caller(CredentialType::Token, $personId, $this->ids->next(), [$scope]));
        $this->permissions->grant($personId, ...$permissions);

        return [$person, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * A person on file with a personal token, holding the permissions given; the token is the person's id.
     *
     * @param  list<Permission>  $permissions  What they hold.
     * @param  ?Person  $person  Who; a new adult when null.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function signedInWithPersonalToken(array $permissions = [], ?Person $person = null): array
    {
        $person ??= $this->people->person();
        $personId = $person->publicId();
        $this->callers->accept($personId->value, new Caller(CredentialType::PersonalToken, $personId, $this->ids->next(), [TokenScope::Everything]));
        $this->permissions->grant($personId, ...$permissions);

        return [$person, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * A person whose address for messages is known to be theirs, since they sign in with it too, so a
     * message to it carries what they typed (SEC-14).
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    protected function knownPerson(?string $name = null): Person
    {
        $person = $this->people->person(name: $name);
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, $this->emailOf($person)));

        return $person;
    }

    /**
     * Destination a message transport of the test's own and give it a state, as an admin would: in use unless
     * the test names another.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     * @param  PluginState  $state  The state an admin first gives it.
     */
    protected function transport(array $abilities = ['carriesEmail'], PluginState $state = PluginState::InUse): InstalledPlugin
    {
        $name = $this->folders->place([
            ...RecordingTransport::placedWith($abilities),
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->readFolders();
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $administration->changeState($this->plugin($name), $state)));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * An installed plugin of the test's own, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function plugin(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }

    /**
     * Tie a person to an account at a chat transport, as an admin would.
     *
     * @param  Person  $person  The person.
     * @param  InstalledPlugin  $plugin  The transport.
     * @return string The account.
     */
    protected function tieChat(Person $person, InstalledPlugin $plugin): string
    {
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->link($person, $plugin, $account, LinkedBy::Hand));

        return $account;
    }

    /**
     * Declare a notification of the test's own, under a key no other test uses.
     *
     * @param  bool  $canBeTurnedOff  Whether a person may switch it off.
     * @param  list<string>  $secretParameters  The parameters that are secret, among `name` and `link`.
     * @param  ?class-string<NotificationReason>  $reason  Its reason check.
     * @param  Audience  $audience  Who it tells.
     */
    protected function declareNotification(bool $canBeTurnedOff = false, array $secretParameters = [], ?string $reason = null, Audience $audience = Audience::Person): NotificationEntry
    {
        $channels = $audience->isPersonal() ? [Channel::Email, Channel::ChatDirectMessage] : [Channel::ChatChannel];
        $entry = new NotificationEntry(
            key: 'test.notice'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: HookName::PersonUpdated,
            receivers: PersonOfHook::class,
            audience: $audience,
            group: NotificationGroup::MembershipAndAccount,
            channels: $channels,
            canBeTurnedOff: $canBeTurnedOff,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: $audience->isPersonal() ? [Wording::long('About {name}', 'Hello {name}. Open {link}.'), Wording::short('Hello {name}. Open {link}.')] : [Wording::short('Hello {name}. Open {link}.')],
            samples: ['name' => 'Sample Person', 'link' => 'https://example.org/sample'],
            secretParameters: $secretParameters,
            reason: $reason,
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);

        return $entry;
    }

    /**
     * A hook as the fan-out hands it to a listener.
     *
     * @param  HookName  $name  The hook.
     * @param  array<string, string|int|bool|null>  $about  What it is about.
     * @param  list<string>  $changedFields  The fields it says changed.
     * @param  ?Person  $causedBy  The person who caused it.
     */
    protected function hook(HookName $name, array $about, array $changedFields = [], ?Person $causedBy = null): HookAnnouncement
    {
        $split = HookAnnouncement::split($about);

        return new HookAnnouncement($this->ids->next(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), $split['ids'], $changedFields, $split['details'], null, $causedBy?->public_id, null);
    }

    /**
     * Run the part's listener on a hook, in a worker as the system.
     *
     * @param  HookAnnouncement  $hook  The hook.
     */
    protected function listen(HookAnnouncement $hook): void
    {
        $this->asJob(function () use ($hook): void {
            $this->app->make(SendHookNotifications::class)->handle($hook);
        });
    }

    /**
     * Do some work in a worker as the system, as a queued job does.
     *
     * @param  \Closure(): void  $work  The work.
     */
    protected function asJob(\Closure $work): void
    {
        $this->actors->actingAs(FakeActorContext::job('queuedJob:runHookListener'), static function () use ($work): bool {
            $work();

            return true;
        });
    }

    /**
     * Take a delivery report as a transport hands it over, in its webhook job.
     *
     * @param  string  $externalId  The transport's id of the message.
     * @param  string  $address  The address.
     * @param  DeliveryReportType  $type  What happened.
     * @param  bool  $permanent  Whether it is for good.
     */
    protected function report(string $externalId, string $address, DeliveryReportType $type, bool $permanent): void
    {
        $report = new DeliveryReport($externalId, $type, $address, $permanent, CarbonImmutable::now()->toDateTimeImmutable());
        $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->make(DeliveryReports::class)->record($report));
    }

    /**
     * Every message recorded for a person, oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<Message>
     */
    protected function messagesOf(Person $person): array
    {
        return array_values((new Message)->newQuery()->where('person_id', $person->id)->orderBy('id')->get()->all());
    }

    /**
     * The states of a person's messages by channel, oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<array{0: string, 1: string}>
     */
    protected function channelStates(Person $person): array
    {
        return array_map(static fn (Message $message): array => [$message->channel->value, $message->state->value], $this->messagesOf($person));
    }

    /**
     * The email address messages to a person go to.
     *
     * @param  Person  $person  The person.
     */
    protected function emailOf(Person $person): string
    {
        return (string) (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_messages', true)->where('type', 'email')->value('value');
    }

    /**
     * A public id that names nothing.
     */
    protected function unknownId(): PublicId
    {
        return $this->ids->next();
    }

    /**
     * Read the test's own plugin folders again.
     */
    private function readFolders(): void
    {
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }
}
