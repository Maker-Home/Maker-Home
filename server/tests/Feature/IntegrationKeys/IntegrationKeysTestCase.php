<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\IntegrationKeys\ChangeIntegrationKeyRequest;
use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\SignInSession;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\QuietKeyAnnouncements;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingLimitRecords;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;

/**
 * The base of the integration keys part's tests: every step real, end to end. People sign in through the
 * sign-in part's fixture and carry a token; a key is presented in `MH-Integration-Key` and checked by the
 * part's own verifier; the permission function is the real one over real roles and what each key was
 * given. Reauthentications are given unless a test takes them back, and hooks are recorded.
 *
 * Each test calls from an address of its own, so that one test's refused credentials are never counted
 * against another's.
 */
abstract class IntegrationKeysTestCase extends ApiTestCase
{
    protected RecordingHookAnnouncer $hooks;

    protected ScriptedReauthentications $reauthentications;

    protected CallerFixture $callers;

    protected PublicIdGenerator $ids;

    /** The address this test calls from. */
    protected string $address;

    /** How many addresses this run has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([IntegrationKeyService::class, QuietKeyAnnouncements::class, RoleGrantService::class, SystemAdmins::class, RoleService::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->callers = $this->app->make(CallerFixture::class);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $n = self::$addresses++;
        $this->address = '2001:db8:15:'.dechex($n + 1).'::1';
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);
    }

    /**
     * Call an operation, as the base class does, each call as a request of its own: Passport keeps what
     * it found for the rest of a request, and the API layer's input step would hand the next call within
     * this application the form request it bound.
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
        Once::flush();
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([ListIntegrationKeysRequest::class, MakeIntegrationKeyRequest::class, ChangeIntegrationKeyRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in with a token, holding a role of this test's own: every area at none but those
     * named, and the permissions apart given.
     *
     * @param  array<string, Level>  $levels  Area value to level; the system area at manage when not given.
     * @param  list<Permission>  $apart  The role's permissions apart.
     * @return array{personId: string, headers: array<string, string>, session: SignInSession, person: Person, grant: RoleGrant, role: Role}
     */
    protected function admin(array $levels = [Area::System->value => Level::Manage], array $apart = []): array
    {
        $signedIn = $this->callers->admin();
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), $apart));
        $grant = $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return ['personId' => $signedIn['person']->public_id, 'headers' => $signedIn['headers'], 'session' => $signedIn['session'], 'person' => $signedIn['person'], 'grant' => $grant, 'role' => $role];
    }

    /**
     * Make a key through the operation, as an admin who holds what it is given.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  list<string>  $permissions  The permission keys it is given.
     * @param  array<string, mixed>  $more  More fields of the body.
     * @return array{id: string, key: string}
     */
    protected function makeKey(array $as, array $permissions, array $more = []): array
    {
        $response = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'permissions' => $permissions, ...$more], $as);
        $response->assertStatus(201);

        return ['id' => (string) $response->json('integrationKey.id'), 'key' => (string) $response->json('key')];
    }

    /**
     * The header that presents a key.
     *
     * @param  string  $key  The key's text.
     * @return array<string, string>
     */
    protected function withKey(string $key): array
    {
        return ['MH-Integration-Key' => $key];
    }

    /**
     * The hooks of a name announced so far, with what each was about.
     *
     * @param  HookName  $hook  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $hook): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$name, $facts]) {
            if ($name === $hook) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * How many audit entries the trail holds about one key, of one action.
     *
     * @param  string  $publicId  The key's id.
     * @param  string  $action  `created`, `updated` or `deleted`.
     */
    protected function entries(string $publicId, string $action): int
    {
        return DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $publicId)->where('action', $action)->count();
    }

    /**
     * A mailing list's id that a holding may be limited to, as the messages part would say it is on file.
     */
    protected function limitedToAList(): string
    {
        $listId = $this->ids->next()->value;
        $records = new HoldingLimitRecords;
        $records->add(HoldingLimitType::MailingList, static fn (string $recordId): bool => $recordId === $listId);
        $this->app->instance(HoldingLimitRecords::class, $records);
        $this->app->forgetInstance(RoleGrantService::class);

        return $listId;
    }

    /**
     * Give a person the starting role that carries global admin, and the mark, limited to one mailing list.
     *
     * @param  Person  $person  The person.
     * @param  string  $listId  The list's id.
     */
    protected function giveSystemAdminLimitedTo(Person $person, string $listId): void
    {
        $role = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
        $this->assertInstanceOf(Role::class, $role);
        $this->assertContains(Permission::SystemSignInPass, $this->app->make(RoleHoldings::class)->gives($role), 'The starting role gives the mark.');
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::MailingList, $listId)));
    }
}
