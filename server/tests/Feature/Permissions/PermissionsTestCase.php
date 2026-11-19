<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Roles\ChangeGivenRoleRequest;
use App\Http\Requests\Roles\ChangeRoleRequest;
use App\Http\Requests\Roles\CreateRoleRequest;
use App\Http\Requests\Roles\GiveRoleRequest;
use App\Http\Requests\Roles\ListGivenRolesRequest;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\HoldingsMemo;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Services\Permissions\RolesReferenceHolder;
use App\Services\Permissions\StartingRoleSeeder;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Database\PostgresNamedLock;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Closure;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Permissions\CrossingRolesLock;
use Tests\Support\StaticSettings;

/**
 * The base of the permissions part's tests: the real permission function over real people and roles,
 * callers named by bearer token, reauthentications given unless a test takes them back, hooks recorded,
 * every setting at its default, and the people fixture.
 *
 * Setup that writes records runs as a person acting, outside any request, through {@see asSomeone()}.
 * Roles made here carry names of their own, and the run's database is shared by every test, so a test
 * counts only what it made. The one rule that reads the whole system, that somebody keeps the global
 * admin permission, is tested inside {@see withOnlyAdmin()}, which rolls back.
 */
abstract class PermissionsTestCase extends ApiTestCase
{
    protected ScriptedCallerIdentifier $callers;

    protected ScriptedReauthentications $reauthentications;

    protected PersonFixture $fixture;

    protected StaticSettings $settings;

    protected PublicIdGenerator $ids;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->app->instance(HookAnnouncer::class, new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class)));
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->fixture = $this->app->make(PersonFixture::class);
        $this->ids = $this->app->make(PublicIdGenerator::class);
    }

    /**
     * Call an operation, as the base class does, and then forget the form request the call bound, which
     * the API layer's input step would otherwise hand the next call within this application.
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
        foreach ([PagedListRequest::class, CreateRoleRequest::class, ChangeRoleRequest::class, GiveRoleRequest::class, ChangeGivenRoleRequest::class, ListGivenRolesRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A query over one of the part's records, for reading back what a service stored.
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
     * Run setup as a person acting, outside any request.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work  The setup.
     * @return TResult
     */
    protected function asSomeone(Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $work);
    }

    /**
     * A person of an age, who stands.
     *
     * @param  int  $age  Their age today.
     */
    protected function person(int $age = 34): Person
    {
        return $this->asSomeone(fn (): Person => $this->fixture->person($age));
    }

    /**
     * The header of a person signed in with a token of a scope; the token is a new id.
     *
     * @param  Person  $person  The person.
     * @param  TokenScope  $scope  The token's scope.
     * @return array<string, string>
     */
    protected function signedIn(Person $person, TokenScope $scope = TokenScope::Everything): array
    {
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->callerOf($person, $scope));

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * A caller who is a person with a token of a scope: a browser's sign-in session in which a second
     * factor was just proven.
     *
     * @param  Person  $person  The person.
     * @param  TokenScope  $scope  The token's scope.
     */
    protected function callerOf(Person $person, TokenScope $scope = TokenScope::Everything): Caller
    {
        return $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($person, $scope));
    }

    /**
     * The header of a person with a personal token made for them now; the token is a new id.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    protected function signedInWithPersonalToken(Person $person): array
    {
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->personalTokenCallerOf($person));

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * A caller who is a person with a personal token made for them now.
     *
     * @param  Person  $person  The person.
     */
    protected function personalTokenCallerOf(Person $person): Caller
    {
        return $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->personalTokenCaller($person));
    }

    /**
     * A role of this test's own.
     *
     * @param  array<string, string>  $levels  Area value to level, every area not named at none.
     * @param  list<Permission>  $apart  Its permissions apart.
     */
    protected function role(array $levels = [], array $apart = []): Role
    {
        $all = [];
        foreach (AreaLevels::everywhere(Level::None)->all() as $area => $none) {
            $all[$area] = Level::from($levels[$area] ?? $none->value);
        }

        return $this->asSomeone(fn (): Role => $this->app->make(RoleService::class)->create(
            new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), $apart),
        ));
    }

    /**
     * Give a person a role, given by nobody.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     * @param  ?\DateTimeImmutable  $endsAt  When it ends.
     */
    protected function give(Person $person, Role $role, ?\DateTimeImmutable $endsAt = null): RoleGrant
    {
        $grant = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($person, $role, $endsAt, ActedBy::system()));
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * A new person made a system admin through the part's own service.
     */
    protected function admin(): Person
    {
        $person = $this->person();
        $this->asSomeone(fn (): RoleGrant => $this->app->make(SystemAdmins::class)->make($person));

        return $person;
    }

    /**
     * A person who holds the global admin permission until tomorrow, so they may change roles and are not
     * counted among those who keep it with no end.
     *
     * @param  ?Person  $person  The person; a new one when null.
     */
    protected function limitedAdmin(?Person $person = null): Person
    {
        $person ??= $this->person();
        $role = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
        $this->assertInstanceOf(Role::class, $role);
        $this->give($person, $role, CarbonImmutable::now()->addDay());

        return $person;
    }

    /**
     * Make the roles' lock wait no longer than a test can afford, and run a crossing change once, just
     * before the next change takes it; the part's services are made again to take it.
     *
     * @param  ?Closure(): void  $crossing  The change that crosses; none to only wait less.
     */
    protected function crossing(?Closure $crossing = null): void
    {
        $this->app->instance(NamedLock::class, new CrossingRolesLock($this->app->make(PostgresNamedLock::class), $crossing));
        foreach ([RoleService::class, RoleGrantService::class, SystemAdmins::class, RolesReferenceHolder::class, StartingRoleSeeder::class] as $service) {
            $this->app->forgetInstance($service);
        }
    }

    /**
     * Run some work with one person the only one who holds the global admin permission with no end:
     * every other such holding is ended first, and everything is rolled back afterwards, so the rule
     * that somebody keeps the permission can be met by this person alone.
     *
     * @param  Person  $admin  The one admin left.
     * @param  Closure(): void  $work  The work.
     */
    protected function withOnlyAdmin(Person $admin, Closure $work): void
    {
        DB::beginTransaction();
        try {
            $holdings = $this->app->make(RoleHoldings::class);
            $grants = $this->app->make(RoleGrantService::class);
            $this->asSomeone(function () use ($holdings, $grants, $admin): void {
                foreach ($holdings->current()->whereNull('ends_at')->where('person_id', '!=', $admin->id)->get() as $grant) {
                    if (in_array($grant->person_id, $holdings->lastingSystemAdmins(), true)) {
                        $this->assertTrue($grants->end($grant, ActedBy::system()));
                    }
                }
            });
            $this->assertSame([$admin->id], $holdings->lastingSystemAdmins());
            $work();
        } finally {
            DB::rollBack();
            $this->app->make(HoldingsMemo::class)->forget();
        }
    }
}
