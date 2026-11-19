<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\Guardianships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\People\ChangePersonDateOfBirthRequest;
use App\Http\Requests\People\ChangePersonRequest;
use App\Http\Requests\People\CreatePersonRequest;
use App\Http\Requests\People\ListPeopleRequest;
use App\Http\Requests\People\MergePeopleRequest;
use App\Http\Requests\People\MergePeopleWithSignInRequest;
use App\Http\Requests\People\ReadPersonNeighborsRequest;
use App\Http\Requests\People\ReadPersonRequest;
use App\Http\Requests\People\SetPersonLegalNameRequest;
use App\Http\Requests\People\SuspendPersonRequest;
use App\Http\Requests\SignIn\ChangeSignInAddressForPersonRequest;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Closure;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * The base of the tests of the people operations: each operation called through the whole API layer and
 * the real permission function, over real people, households, guardians and roles. Callers are named by
 * bearer token, reauthentications are given unless a test takes them back, hooks are recorded and every
 * setting is at its default.
 *
 * Setup that writes records runs as a person acting, outside any request, through {@see asSomeone()}.
 * The run's database is shared by every test, so a test reads back only what it made.
 */
abstract class PeopleOperationsTestCase extends ApiTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [
        PagedListRequest::class, ListPeopleRequest::class, CreatePersonRequest::class, ChangePersonRequest::class,
        SetPersonLegalNameRequest::class, ChangePersonDateOfBirthRequest::class, MergePeopleRequest::class,
        MergePeopleWithSignInRequest::class, SuspendPersonRequest::class, ChangeSignInAddressForPersonRequest::class, ReadPersonNeighborsRequest::class, ReadPersonRequest::class,
    ];

    protected ScriptedCallerIdentifier $callers;

    protected ScriptedReauthentications $reauthentications;

    protected RecordingHookAnnouncer $hooks;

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
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([Suspensions::class, PersonRecords::class, SignInAddresses::class, PersonMerger::class, Guardianships::class, Households::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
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
     * Call an operation, as the base class does, then forget the form request the call bound, which the
     * API layer's input step would otherwise hand to the next call within this one application.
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
     * A person who holds a role with a level in the members area and the permissions given apart.
     *
     * @param  Level  $members  The level in the members area.
     * @param  list<Permission>  $apart  The permissions apart.
     */
    protected function staff(Level $members, array $apart = []): Person
    {
        $person = $this->person();
        $this->give($person, $this->role(['members' => $members->value], $apart));

        return $person;
    }

    /**
     * A new person made a system admin through the permissions part's own service.
     */
    protected function admin(): Person
    {
        $person = $this->person();
        $this->asSomeone(fn (): RoleGrant => $this->app->make(SystemAdmins::class)->make($person));

        return $person;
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
     */
    protected function give(Person $person, Role $role): void
    {
        $grant = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
        $this->assertInstanceOf(RoleGrant::class, $grant);
    }

    /**
     * The header of a person signed in with a token of a scope; the token is a new id, and its session is
     * a browser's in which a second factor was just proven.
     *
     * @param  Person  $person  The person.
     * @param  TokenScope  $scope  The token's scope.
     * @return array<string, string>
     */
    protected function signedIn(Person $person, TokenScope $scope = TokenScope::Everything): array
    {
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($person, $scope)));

        return ['Authorization' => 'Bearer '.$token];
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
        $this->callers->accept($token, $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->personalTokenCaller($person)));

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * The hooks of one name announced so far, each with what it was about.
     *
     * @param  HookName  $name  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $name): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts]) {
            if ($hook === $name) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * A query over one of the records, for reading back what an operation stored.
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
     * A person read again from the database.
     *
     * @param  Person  $person  The person as the test holds them.
     */
    protected function fresh(Person $person): Person
    {
        return $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
    }

    /**
     * A public id that names nothing.
     */
    protected function unknownId(): string
    {
        return $this->ids->next()->value;
    }
}
