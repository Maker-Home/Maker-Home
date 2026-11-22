<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\ActorContext;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Access\CheckAccessRequest;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Hardware\SetHardwareDemonstrationRequest;
use App\Http\Requests\Hardware\SetHardwareScreenRequest;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Models\Access\AccessRecord;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclarations;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\WaiverFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Badges\BadgeCodes;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;

/**
 * The base of the access part's tests: every step real, end to end. A key is made through its operation
 * by an admin whose role gives the access check, and presented in `MH-Integration-Key`; the permission
 * function is the real one. A person's code is a real badge's code, signed by a phone enrolled for them
 * through the badges part, and resolved by its real resolver; each read of the enrollments' table is
 * counted, so a test can say that a call refused before any decision resolved nothing.
 * A waiver of the test's own is named as the waiver, which the people the access check fixture makes sign.
 * The log is recorded in memory, settings are their defaults as values a test may change, reauthentications
 * are given, and each test calls from an address of its own.
 */
abstract class AccessTestCase extends ApiTestCase
{
    /** How many reads of the badge enrollments' table this test has made to resolve a text, the making of a code not counted. */
    protected int $codeReads = 0;

    /** Each person's badge, a phone enrolled for them at their first code. */
    private ?BadgeCodes $badges = null;

    protected MemoryLogger $log;

    protected StaticSettings $settings;

    protected CallerFixture $callers;

    protected AccessCheckFixture $states;

    protected PersonFixture $people;

    protected PublicIdGenerator $ids;

    protected WaiverFixture $waivers;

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
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'select') && str_contains($query->sql, 'badge_enrollments')) {
                $this->codeReads++;
            }
        });
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->waivers = $this->app->make(WaiverFixture::class);
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $this->waivers->waiver()->public_id);
        $this->callers = $this->app->make(CallerFixture::class);
        $this->states = $this->app->make(AccessCheckFixture::class);
        $this->people = $this->app->make(PersonFixture::class);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $n = self::$addresses++;
        $this->address = '2001:db8:54:'.dechex($n + 1).'::1';
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);
        BuildingNetwork::allowLoopback($this->address);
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
        foreach ([CheckAccessRequest::class, MakeIntegrationKeyRequest::class, AddHardwareRequest::class, SetHardwareScreenRequest::class, SetHardwareDemonstrationRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in with a token, holding a role of this test's own: the system and access areas
     * at manage unless other levels are given, every other area at none, and the permissions apart given.
     *
     * @param  array<string, Level>  $levels  Area value to level.
     * @param  list<Permission>  $apart  The permissions that stand apart the role carries.
     * @return array{person: Person, headers: array<string, string>, grant: RoleGrant}
     */
    protected function admin(array $levels = [Area::System->value => Level::Manage, Area::Access->value => Level::Manage], array $apart = []): array
    {
        $signedIn = $this->callers->admin();
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), $apart));
        $grant = $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers'], 'grant' => $grant];
    }

    /**
     * A reader added through the operation, as an admin adds it, and set up with a key tied to it, given
     * the reader's preset: the hardware's id, its key and the header that presents it.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $name  What it is called; a name of its own where none is given.
     * @return array{id: string, key: string, headers: array<string, string>}
     */
    protected function setUpReader(array $as, ?string $name = null): array
    {
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => $name ?? 'Sample reader '.$this->ids->next()->value, 'type' => 'reader'], $as)->assertStatus(201);
        $hardware = (new Hardware)->newQuery()->where('public_id', (string) $added->json('id'))->sole();
        $key = DeviceKeys::make($this->app, $hardware, $this->people->person()->publicId())->text->text();

        return ['id' => $hardware->public_id, 'key' => $key, 'headers' => ['MH-Integration-Key' => $key]];
    }

    /**
     * Make a key through its operation, as an admin who holds what it is given.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  list<string>  $permissions  The permission keys it is given.
     * @return array{id: string, key: string, headers: array<string, string>}
     */
    protected function makeKey(array $as, array $permissions = ['access.check.start']): array
    {
        $response = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Sample reader '.$this->ids->next()->value, 'permissions' => $permissions], $as);
        $response->assertStatus(201);
        $key = (string) $response->json('key');

        return ['id' => (string) $response->json('integrationKey.id'), 'key' => $key, 'headers' => ['MH-Integration-Key' => $key]];
    }

    /**
     * A key that holds the check, made by an admin of the test's own.
     *
     * @return array<string, string> The header that presents it.
     */
    protected function reader(): array
    {
        return $this->makeKey($this->admin()['headers'])['headers'];
    }

    /**
     * A badge's code of the production shape that nobody holds: signed by a phone no person enrolled, for
     * a person and an enrollment of new ids, made now.
     */
    protected function newCode(): string
    {
        return PhoneKey::make()->code($this->ids->next()->value, $this->ids->next()->value, now()->getTimestamp());
    }

    /**
     * A new badge's code of a person, as their phone shows it a moment after the last one
     * ({@see BadgeCodes}): no answer carries the notice of a new phone, and no code is refused as shown
     * already.
     *
     * @param  Person  $person  Whose it is.
     */
    protected function codeOf(Person $person): string
    {
        $reads = $this->codeReads;
        $this->badges ??= $this->app->make(BadgeCodes::class);
        $text = $this->badges->codeOf($person);
        $this->codeReads = $reads;

        return $text;
    }

    /**
     * A text of the shape a printed code had, `mhc_` and 43 letters and digits: the printed code is
     * withdrawn, so it is a text that belongs to nobody, as any other is.
     */
    protected function formerPrintedCode(): string
    {
        return 'mhc_'.substr($this->ids->next()->value.$this->ids->next()->value, 0, 43);
    }

    /**
     * Check a credential with start.
     *
     * @param  string  $credential  What was scanned.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function check(string $credential, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $credential, 'action' => 'start'], $as);
    }

    /**
     * The records written since a record, or since the start when none.
     *
     * @param  ?int  $after  The row key of the last record seen; null for every record.
     * @return list<AccessRecord>
     */
    protected function recordsAfter(?int $after): array
    {
        return array_values($this->stored(AccessRecord::class)->where('id', '>', $after ?? 0)->orderBy('id')->get()->all());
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
     * The row key of the newest record, or 0 when there is none.
     */
    protected function lastRecord(): int
    {
        return (int) $this->stored(AccessRecord::class)->max('id');
    }
}
