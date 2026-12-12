<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Contracts\Authorizer;
use App\Enums\Integrations\PluginState;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\DirectorySyncs\ChangeDirectorySyncRequest;
use App\Http\Requests\DirectorySyncs\CreateDirectorySyncRequest;
use App\Http\Requests\DirectorySyncs\ListChatChannelsRequest;
use App\Http\Requests\DirectorySyncs\ListDirectorySyncsRequest;
use App\Http\Requests\DirectorySyncs\ReadDirectorySyncNeighborsRequest;
use App\Jobs\DirectorySyncs\SendDirectorySyncNotice;
use App\Models\DirectorySyncs\DirectorySync;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\DirectorySyncs\DirectorySyncRuns;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\DirectorySyncs\DirectorySyncWriting;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Notifications\NotificationsTestCase;
use Tests\Support\DirectorySyncs\KeepingTransport;
use Tests\Support\DirectorySyncs\KeptChatChannels;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeMessageTransportPlugin;
use Tests\Support\Roles\GrantsPermissions;

/**
 * The base of the channels part's tests: the notifications part's base, with a chat transport that keeps
 * its channels' members placed as a plugin folder of the test's own, found and guarded by the real
 * registry, and handing its calls to one transport in memory; an email transport that keeps what it
 * carries; and the channels' notices pushed as jobs the test then works by hand.
 */
abstract class DirectorySyncsTestCase extends NotificationsTestCase
{
    use GrantsPermissions;

    protected KeptChatChannels $kept;

    protected FakeMessageTransportPlugin $fake;

    /** @var array<int, true> The notices worked already, by their job's object id. */
    private array $worked = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = new FakeMessageTransportPlugin($this->app->make(ClockInterface::class));
        $this->kept = new KeptChatChannels;
        $this->kept->fake = $this->fake;
        $this->swap(KeptChatChannels::class, $this->kept);
        $this->swap(Authorizer::class, new DirectorySyncsPermissions($this->permissions));
        Bus::fake([SendDirectorySyncNotice::class]);
    }

    /**
     * Call an operation, then forget the channels' form requests the call bound.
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
        foreach ([CreateDirectorySyncRequest::class, ChangeDirectorySyncRequest::class, ListDirectorySyncsRequest::class, ReadDirectorySyncNeighborsRequest::class, ListChatChannelsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Channel a chat transport of the test's own that keeps its channels' members, and give it a state.
     *
     * @param  list<string>  $abilities  What it declares.
     * @param  PluginState  $state  The state an admin gives it.
     */
    protected function keeper(array $abilities = ['carriesChat', 'postsToDestinations', 'managesChatChannelMembers'], PluginState $state = PluginState::InUse): InstalledPlugin
    {
        $name = $this->folders->place([
            'class' => KeepingTransport::class,
            'services' => [],
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $administration->changeState($this->plugin($name), $state)));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * A channel at the transport in memory, with its members.
     *
     * @param  list<string>  $members  The accounts in it, the app's own among them.
     * @return string Its id.
     */
    protected function channelId(array $members = [FakeMessageTransportPlugin::OWN_ACCOUNT]): string
    {
        $id = 'C'.strtoupper(bin2hex(random_bytes(5)));
        $this->fake->chatChannels[$id] = ['name' => 'channel-'.strtolower($id), 'private' => false, 'members' => $members];

        return $id;
    }

    /**
     * The accounts in a channel now, in order.
     *
     * @param  string  $channelId  The channel's id.
     * @return list<string>
     */
    protected function membersOf(string $channelId): array
    {
        $members = $this->fake->chatChannels[$channelId]['members'];
        sort($members);

        return $members;
    }

    /**
     * A role of the test's own, holding no permission.
     */
    protected function role(): Role
    {
        return $this->actors->actingAs(FakeActorContext::person(), fn (): Role => DB::transaction(fn (): Role => $this->app->make(RoleService::class)->create(new RoleDefinition('Channel role '.$this->ids->next()->value, []))));
    }

    /**
     * Give a person a role.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     */
    protected function grantRoleTo(Person $person, Role $role): RoleGrant
    {
        $grant = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system())));
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * End a person's holding of a role, so they leave its set.
     *
     * @param  RoleGrant  $grant  The holding.
     */
    protected function end(RoleGrant $grant): void
    {
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()))));
    }

    /**
     * Make a channel a directory sync for a role's holders, as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  string  $channelId  The channel's id.
     * @param  Role  $role  The role whose holders it follows.
     */
    protected function synced(InstalledPlugin $plugin, string $channelId, Role $role): DirectorySync
    {
        $channel = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(DirectorySyncs::class)->create(
            new DirectorySyncWriting($plugin->id->value, new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id), $channelId, null, false),
        )));
        $this->assertInstanceOf(DirectorySync::class, $channel);

        return $channel;
    }

    /**
     * One run of a channel, as the system, as the scheduled job runs it.
     *
     * @param  DirectorySync  $channel  The channel.
     * @return bool Whether the run worked on it.
     */
    protected function syncOnce(DirectorySync $channel): bool
    {
        return $this->actors->actingAs(FakeActorContext::job('directorySyncs.run'), fn (): bool => $this->app->make(DirectorySyncRuns::class)->sync($channel->refresh()));
    }

    /**
     * The notices pushed so far, worked as the queue's worker would, each once.
     *
     * @return list<SendDirectorySyncNotice> The jobs worked.
     */
    protected function workNotices(): array
    {
        $jobs = [];
        foreach (Bus::dispatched(SendDirectorySyncNotice::class) as $job) {
            $this->assertInstanceOf(SendDirectorySyncNotice::class, $job);
            if (isset($this->worked[spl_object_id($job)])) {
                continue;
            }
            $this->worked[spl_object_id($job)] = true;
            $this->asJob(function () use ($job): void {
                $this->app->call([$job, 'handle']);
            });
            $jobs[] = $job;
        }

        return $jobs;
    }

    /**
     * A person who holds the membership role and can be reached by email, so a notice to it reaches them.
     */
    protected function membershipAdmin(): Person
    {
        $person = $this->knownPerson();
        $role = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->whereNull('retired_at')->firstOrFail();
        $this->grantRoleTo($person, $role);

        return $person;
    }
}
