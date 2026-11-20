<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Console\Commands\Test\FrontendCredentials;
use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\PersonRecords;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\SettingDeclarations;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\FrontendFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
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
 * The ground of the tests of an operation an integration key does and records (docs/design.md API-22,
 * PRM-12, AUD-1): callers identified as the server identifies them, a person signed in with a role of the
 * test's own, a person's personal token, the frontend's key beside a person's token, and keys that call
 * alone, each made by a maker of its own. The clock is stopped at the start of each test.
 */
abstract class KeyActsTestCase extends ApiTestCase
{
    protected FakeActorContext $actors;

    protected RecordingHookAnnouncer $hooks;

    protected StaticSettings $settings;

    protected CallerFixture $callers;

    protected ScriptedReauthentications $reauthentications;

    protected PersonFixture $people;

    /** How many tests have called from an address of their own, so no two share a rate limit. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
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
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->people = $this->app->make(PersonFixture::class);
        $this->callers = $this->app->make(CallerFixture::class);
        $n = self::$addresses++;
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:68:'.dechex($n + 1).'::3']);
    }

    /**
     * Call an operation, as the base class does, and then forget what the call bound.
     *
     * @param  string  $method  The method.
     * @param  string  $uri  The path.
     * @param  ?array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ($this->formRequests() as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * The form requests the operations of the test bind, forgotten after each call.
     *
     * @return list<class-string>
     */
    protected function formRequests(): array
    {
        return [];
    }

    /**
     * A person signed in with a second factor just proven, who holds a role of the test's own that gives
     * some permissions.
     *
     * @param  list<Permission>  $permissions  What their role gives; none for no role.
     * @param  ?Person  $person  Who; a new adult with a sign-in when null.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function signedIn(array $permissions = [], ?Person $person = null): array
    {
        $made = $this->callers->signedIn($person);
        if ($permissions !== []) {
            $this->give($made['person'], $permissions);
        }

        return [$made['person'], $made['headers']];
    }

    /**
     * A person with a second factor set up and a personal token, who holds a role of the test's own.
     *
     * @param  list<Permission>  $permissions  What their role gives.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that carries the token.
     */
    protected function withPersonalToken(array $permissions): array
    {
        [$person] = $this->signedIn($permissions);

        return [$person, $this->callers->withPersonalToken($person)['headers']];
    }

    /**
     * A person signed in with a role of the test's own, whose token is sent beside the frontend's key.
     *
     * @param  list<Permission>  $permissions  What their role gives.
     * @return array{0: Person, 1: array<string, string>} The person, and the headers of the call.
     */
    protected function besideFrontendKey(array $permissions): array
    {
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$person, $headers] = $this->signedIn($permissions);

        return [$person, [...$headers, 'MH-Integration-Key' => $given->frontendKey]];
    }

    /**
     * Give a person a role of the test's own that gives some permissions, given by nobody.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  What it gives.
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
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(6)), new AreaLevels($levels), $apart));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
    }

    /**
     * A key that calls alone, made by a new maker whose role gives its permissions.
     *
     * @param  list<Permission>  $permissions  What the key is given.
     */
    protected function key(array $permissions): MadeKey
    {
        return KeysAlone::make($this->app, $this->people, $permissions);
    }

    /**
     * The person who made a key.
     *
     * @param  MadeKey  $made  The key.
     */
    protected function makerOf(MadeKey $made): Person
    {
        return $this->app->make(PersonRecords::class)->find($made->key->made_by_person) ?? throw new \LogicException('A key\'s maker is on file.');
    }

    /**
     * A record's model's query, read as stored, with no scope of the part's own.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  The record's model.
     * @return Builder<TModel>
     */
    protected function stored(string $model): Builder
    {
        return $model::query()->withoutGlobalScopes();
    }

    /**
     * That the newest audit entry of a record names a key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    protected function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }

    /**
     * Run some calls while a column that keeps a key is not there yet, as before its migration has run, and
     * take the database back after.
     *
     * @param  string  $table  The table.
     * @param  string  $column  The key's column.
     * @param  list<class-string>  $holders  The services the application keeps once made that hold the
     *                                       columns' answers, made again around the calls.
     * @param  \Closure(): void  $calls  The calls.
     */
    protected function whileColumnIsPending(string $table, string $column, array $holders, \Closure $calls): void
    {
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($table, $column): void {
                DB::statement("ALTER TABLE {$table} DROP COLUMN {$column}");
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            foreach ($holders as $holder) {
                $this->app->forgetInstance($holder);
            }
            $calls();
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
            foreach ($holders as $holder) {
                $this->app->forgetInstance($holder);
            }
        }
    }

    /**
     * That a refusal answers a key as unavailable while its column is pending.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function assertUnavailable(TestResponse $response): void
    {
        $response->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
    }
}
