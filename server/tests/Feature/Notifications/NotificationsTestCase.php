<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\FreshProofVerifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\Notifications\NotificationReason;
use App\Contracts\People\SignInAddresses;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Enums\Integrations\DeliveryReportKind;
use App\Enums\Integrations\ProviderState;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TiedBy;
use App\Enums\Notifications\Timing;
use App\Enums\People\SignInAddressOutcome;
use App\Http\Requests\Messages\ChangeNotificationRequest;
use App\Http\Requests\Messages\PreviewNotificationRequest;
use App\Http\Requests\Messages\SendNotificationTestRequest;
use App\Http\Requests\Messages\TieChatAccountRequest;
use App\Http\Requests\PagedListRequest;
use App\Listeners\Notifications\SendHookNotifications;
use App\Models\Notifications\Message;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Support\Api\Caller;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Integrations\InstalledProvider;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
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
use Tests\Support\Api\ScriptedFreshProofs;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestProviderFolders;
use Tests\Support\MemoryLogger;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;
use Tests\Support\StaticSettings;

/**
 * The base of the notifications part's integration and operation tests: a person acting, hooks
 * recorded, every setting at its default as values a test can change, callers named by bearer token,
 * the part's own permission fake, fresh proofs given, a log kept in memory, and message transports
 * placed as provider folders of the test's own, found and guarded by the real registry and keeping what
 * they carry in one outbox. Only the test's own folders are read, so no other test's transport is used.
 */
abstract class NotificationsTestCase extends ApiTestCase
{
    protected FakeActorContext $actors;

    protected RecordingHookAnnouncer $hooks;

    protected StaticSettings $settings;

    protected ScriptedCallerIdentifier $callers;

    protected NotificationsPermissions $permissions;

    protected ScriptedFreshProofs $proofs;

    protected PublicIdGenerator $ids;

    protected PersonFixture $people;

    protected TransportOutbox $outbox;

    protected MemoryLogger $log;

    protected TestProviderFolders $folders;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->app->instance(ActorContext::class, $this->actors);
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new NotificationsPermissions;
        $this->proofs = new ScriptedFreshProofs;
        $this->proofs->given = true;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->app->instance(FreshProofVerifier::class, $this->proofs);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->outbox = new TransportOutbox;
        $this->app->instance(TransportOutbox::class, $this->outbox);
        $this->folders = new TestProviderFolders;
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
        foreach ([PagedListRequest::class, ChangeNotificationRequest::class, PreviewNotificationRequest::class, SendNotificationTestRequest::class, TieChatAccountRequest::class] as $formRequest) {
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
        $credential = $scope === TokenScope::PersonalToken ? CredentialKind::PersonalToken : CredentialKind::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        $this->permissions->hold($personId, ...$permissions);

        return [$person, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * A person whose address for messages is known to be theirs, since they sign in with it too, so a
     * message to it carries what they typed (R80).
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    protected function knownPerson(?string $name = null): Person
    {
        $person = $this->people->person(name: $name);
        $this->assertSame(SignInAddressOutcome::Changed, $this->app->make(SignInAddresses::class)->changeOwn($person, $this->emailOf($person)));

        return $person;
    }

    /**
     * Place a message transport of the test's own and give it a state, as an admin would: in use unless
     * the test names another.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     * @param  ProviderState  $state  The state an admin first gives it.
     */
    protected function transport(array $abilities = ['carriesEmail'], ProviderState $state = ProviderState::InUse): InstalledProvider
    {
        $name = $this->folders->place([
            'class' => RecordingTransport::class,
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->readFolders();
        $administration = $this->app->make(ProviderAdministration::class);
        $provider = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $administration->changeState($this->provider($name), $state)));
        $this->assertInstanceOf(InstalledProvider::class, $provider);

        return $provider;
    }

    /**
     * An installed provider of the test's own, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function provider(string $name): InstalledProvider
    {
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === $name) {
                return $provider;
            }
        }
        $this->fail("No provider {$name} is installed.");
    }

    /**
     * Tie a person to an account at a chat transport, as an admin would.
     *
     * @param  Person  $person  The person.
     * @param  InstalledProvider  $provider  The transport.
     * @return string The account.
     */
    protected function tieChat(Person $person, InstalledProvider $provider): string
    {
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->tie($person, $provider, $account, TiedBy::Hand));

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

        return new HookAnnouncement($this->ids->next(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), $split['ids'], $changedFields, $split['facts'], null, $causedBy?->public_id, null);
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
     * @param  string  $providerMessageId  The transport's id of the message.
     * @param  string  $address  The address.
     * @param  DeliveryReportKind  $kind  What happened.
     * @param  bool  $permanent  Whether it is for good.
     */
    protected function report(string $providerMessageId, string $address, DeliveryReportKind $kind, bool $permanent): void
    {
        $report = new DeliveryReport($providerMessageId, $kind, $address, $permanent, CarbonImmutable::now()->toDateTimeImmutable());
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
        return (string) (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_messages', true)->where('kind', 'email')->value('value');
    }

    /**
     * A public id that names nothing.
     */
    protected function unknownId(): PublicId
    {
        return $this->ids->next();
    }

    /**
     * Read the test's own provider folders again.
     */
    private function readFolders(): void
    {
        $this->app->instance(ProviderFolders::class, new ProviderFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(ProviderRegistry::class);
    }
}
