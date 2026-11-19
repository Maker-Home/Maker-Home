<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Memberships\AssignMembershipRequest;
use App\Http\Requests\Memberships\ChangePlanRequest;
use App\Http\Requests\Memberships\CreatePlanRequest;
use App\Http\Requests\Memberships\EndMembershipRequest;
use App\Http\Requests\Memberships\ListMembershipsRequest;
use App\Http\Requests\Memberships\ReadMembershipNeighborsRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\MembershipService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * The base of the memberships part's integration and operation tests: a person acting, hooks recorded,
 * every setting at its default as values a test can change, reauthentications the test gives, and the
 * people, memberships and callers fixtures.
 *
 * Every step of an operation is the real one: a caller signs in through the sign-in part's fixture and
 * carries a real token, and the permission function is the real one over real roles and the real
 * relationships of PRM-15. A caller given permissions holds a role of the test's own that gives them,
 * in a session where a second factor was just proven. Each test calls from an address of its own, so
 * no test's calls are counted against another's.
 */
abstract class MembershipsTestCase extends ApiTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, CreatePlanRequest::class, ChangePlanRequest::class, AssignMembershipRequest::class, EndMembershipRequest::class, ListMembershipsRequest::class, ReadMembershipNeighborsRequest::class];

    protected FakeActorContext $actors;

    protected RecordingHookAnnouncer $hooks;

    protected StaticSettings $settings;

    protected CallerFixture $callers;

    protected ScriptedReauthentications $reauthentications;

    protected PublicIdGenerator $ids;

    protected PersonFixture $people;

    protected MembershipFixture $fixture;

    /** How many addresses this run has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->app->instance(ActorContext::class, $this->actors);
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([MembershipAnnouncements::class, MembershipService::class, RoleGrantService::class, RoleService::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->people = $this->app->make(PersonFixture::class);
        $this->fixture = $this->app->make(MembershipFixture::class);
        $this->callers = $this->app->make(CallerFixture::class);
        $n = self::$addresses++;
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:17:'.dechex($n + 1).'::1']);
    }

    /**
     * Call an operation, as the base class does, each call as a request of its own: Passport keeps what
     * it found for the rest of a request, and the API layer's input step would hand the next call within
     * this application the form request it bound. The person acting for the fixtures is put back after.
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
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A person signed in through the sign-in part's fixture, with a token of the given scope. Given
     * permissions, they hold a role of this test's own that gives them, with a second factor just
     * proven.
     *
     * @param  list<Permission>  $permissions  What their role gives; none for no role.
     * @param  TokenScope  $scope  The token's scope.
     * @param  ?Person  $person  Who; a new adult with a sign-in when null.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function signedIn(array $permissions = [], TokenScope $scope = TokenScope::Everything, ?Person $person = null): array
    {
        $made = $this->callers->signedIn($person);
        if ($permissions !== []) {
            $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
            $this->give($made['person'], $permissions);
        }

        return [$made['person'], $made['headers']];
    }

    /**
     * A person with a personal token made through the sign-in part's fixture. Given permissions, they hold
     * a role of this test's own that gives them.
     *
     * @param  list<Permission>  $permissions  What their role gives; none for no role.
     * @param  ?Person  $person  Who; a new adult with a sign-in when null.
     * @return array{0: Person, 1: array<string, string>, 2: string} The person, the header that carries the
     *                                                               token, and the token's id, which the trail
     *                                                               names as the session of what it does.
     */
    protected function signedInWithPersonalToken(array $permissions = [], ?Person $person = null): array
    {
        $made = $this->callers->withPersonalToken($person);
        if ($permissions !== []) {
            $this->give($made['person'], $permissions);
        }

        return [$made['person'], $made['headers'], $made['session']->public_id];
    }

    /**
     * The sign-in sessions the trail names as the ones that made a record: those of the entries of its first
     * write.
     *
     * @param  string  $publicId  The record's public id.
     * @return list<?string>
     */
    protected function madeInSessions(string $publicId): array
    {
        $first = DB::table('audit_entries')->where('record_public_id', $publicId)->min('sequence');

        /** @var list<?string> */
        return DB::table('audit_entries')->where('record_public_id', $publicId)->where('sequence', $first)->pluck('sign_in_session_id')->all();
    }

    /**
     * Give a person a role of this test's own: in each area the highest level the permissions given
     * need there, and those that stand apart from the levels apart.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  What the role gives.
     */
    protected function give(Person $person, array $permissions): void
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $apart = [];
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level === null) {
                $apart[] = $permission;

                continue;
            }
            $area = $permission->area()->value;
            if (! $levels[$area]->includes($level)) {
                $levels[$area] = $level;
            }
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), $apart));
        $grant = $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);
    }

    /**
     * The actor of an import run.
     */
    protected static function importActor(): Actor
    {
        return new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import');
    }

    /**
     * The hooks of one name announced so far about one membership.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $membershipId  The membership's public id.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $name, string $membershipId): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts]) {
            if ($hook === $name && ($facts['membershipId'] ?? null) === $membershipId) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * How many audit entries the trail holds, so a test can show that reading stored nothing.
     */
    protected function auditEntries(): int
    {
        return DB::table('audit_entries')->count();
    }

    /**
     * A query over one of the records, for reading back what a service stored.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  The record's model.
     * @return Builder<TModel>
     */
    protected function stored(string $model): Builder
    {
        return (new $model)->newQuery();
    }

    /**
     * A public id that names nothing.
     */
    protected function unknownId(): PublicId
    {
        return $this->ids->next();
    }
}
