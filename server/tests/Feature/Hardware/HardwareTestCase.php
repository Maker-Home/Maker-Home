<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Hardware\ChangeHardwareRequest;
use App\Http\Requests\Hardware\ListHardwareRequest;
use App\Http\Requests\Hardware\SetHardwareScreenRequest;
use App\Http\Requests\Hardware\UnlockHardwareRequest;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\SignInSession;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Uri;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\DeviceKeys;

/**
 * The base of the hardware part's integration and operation tests, on the integration keys part's base, each call
 * a request of its own and a hardware's key working from the address the test calls from.
 */
abstract class HardwareTestCase extends IntegrationKeysTestCase
{
    /** Whether the test's calls are sent over plain HTTP, with no TLS; null until the test says. */
    private ?bool $plain = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The keys' service holds the announcer this test bound, and the hardware's holds the keys'.
        foreach ([HardwareService::class, HardwareResources::class] as $holdsKeys) {
            $this->app->forgetInstance($holdsKeys);
        }
        BuildingNetwork::allowLoopback($this->address);
    }

    /**
     * Call an operation, as the base class does, forgetting the hardware's form requests after it.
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
        foreach ([ListHardwareRequest::class, AddHardwareRequest::class, ChangeHardwareRequest::class, SetHardwareScreenRequest::class, UnlockHardwareRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * An admin who manages the hardware: every permission of the access area, and nothing else.
     *
     * @return array{personId: string, headers: array<string, string>, session: SignInSession, person: Person, grant: RoleGrant, role: Role}
     */
    protected function manager(): array
    {
        return $this->admin(self::everyPermissionOf([Area::Access]));
    }

    /**
     * Add a reader through the operation, not set up yet.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $name  What it is called; a name of its own where none is given.
     * @return array{id: string}
     */
    protected function addReader(array $as, ?string $name = null): array
    {
        $response = $this->callOperation('POST', '/api/v1/hardware', ['name' => $name ?? 'Reader '.$this->ids->next()->value, 'type' => 'reader'], $as);
        $response->assertStatus(201);

        return ['id' => (string) $response->json('id')];
    }

    /**
     * A reader added through the operation and set up with a key tied to it, given the reader's preset,
     * made by a person of its own: its id and its key.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $name  What it is called; a name of its own where none is given.
     * @return array{id: string, key: string}
     */
    protected function reader(array $as, ?string $name = null): array
    {
        $added = $this->addReader($as, $name);

        return ['id' => $added['id'], 'key' => $this->keyFor($added['id'])];
    }

    /**
     * A legacy reader added through the operation at an area of its own, and set up with a key tied to it,
     * given its type's preset (SEC-68): its id, its key and the key's id.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return array{id: string, key: string, keyId: string}
     */
    protected function legacyReader(array $as): array
    {
        $areaId = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $as)->assertStatus(201)->json('id');
        $id = (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Door '.$this->ids->next()->value, 'type' => 'legacyReader', 'location' => ['type' => 'area', 'id' => $areaId]], $as)->assertStatus(201)->json('id');
        $made = DeviceKeys::make($this->app, $this->stored(Hardware::class)->where('public_id', $id)->sole(), $this->app->make(PersonFixture::class)->person()->publicId());

        return ['id' => $id, 'key' => $made->text->text(), 'keyId' => $made->key->public_id];
    }

    /**
     * Add a legacy reader through the operation at an area of its own, not set up: no key is tied to it.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return string Its id.
     */
    protected function addLegacyReader(array $as): string
    {
        $areaId = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => null], $as)->assertStatus(201)->json('id');

        return (string) $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Door '.$this->ids->next()->value, 'type' => 'legacyReader', 'location' => ['type' => 'area', 'id' => $areaId]], $as)->assertStatus(201)->json('id');
    }

    /**
     * Send the test's later calls on a listener the web server names, or on none, with no TLS unless asked
     * (SEC-68): the plain listener of legacy hardware where none is given.
     *
     * @param  ?string  $listener  What the web server names the listener; null for no name.
     * @param  ?string  $address  The connection's address; the test's own where none is given.
     * @param  bool  $tls  Whether the calls come with TLS.
     */
    protected function onPlainListener(?string $listener = 'legacyHardware', ?string $address = null, bool $tls = false): void
    {
        $this->plain = ! $tls;
        $this->withServerVariables(['REMOTE_ADDR' => $address ?? $this->address, 'MH_LISTENER' => $listener]);
    }

    /**
     * The address a call is sent to: over plain HTTP, or over HTTPS, once the test has said which
     * ({@see onPlainListener()}); the scheme of the address is what marks a test's request as come with TLS.
     *
     * @param  string|Uri  $uri  The address as the test gave it.
     */
    #[\Override]
    protected function prepareUrlForRequest(mixed $uri): string
    {
        $url = (string) parent::prepareUrlForRequest($uri);

        return match ($this->plain) {
            true => (string) preg_replace('#^https://#', 'http://', $url),
            false => (string) preg_replace('#^http://#', 'https://', $url),
            null => $url,
        };
    }

    /**
     * Set up a piece of hardware with a key tied to it, given its type's preset, made by a person of its
     * own: the key's text.
     *
     * @param  string  $hardwareId  The piece's id.
     */
    protected function keyFor(string $hardwareId): string
    {
        return DeviceKeys::make($this->app, $this->stored(Hardware::class)->where('public_id', $hardwareId)->sole(), $this->app->make(PersonFixture::class)->person()->publicId())->text->text();
    }

    /**
     * Set up a piece of hardware through `makeIntegrationKey`, with its type's preset.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $hardwareId  The piece's id.
     * @param  HardwareType  $type  Its type.
     * @param  array<string, mixed>  $more  Fields of the body in place of the preset's.
     * @return TestResponse<Response>
     */
    protected function setUpWithKey(array $as, string $hardwareId, HardwareType $type = HardwareType::Reader, array $more = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/integrationKeys', [...DeviceKeys::body($hardwareId, $type), ...$more], $as);
    }

    /**
     * How many audit entries the trail holds about one piece of hardware, of one action.
     *
     * @param  string  $publicId  The piece's id.
     * @param  string  $action  `created`, `updated` or `deleted`.
     */
    protected function hardwareEntries(string $publicId, string $action): int
    {
        return DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $publicId)->where('action', $action)->count();
    }

    /**
     * The read of a key's own state.
     *
     * @param  string  $key  The key's text.
     * @return TestResponse<Response>
     */
    protected function current(string $key): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->withKey($key));
    }

    /**
     * A reader's unlock ask: whether its own place is kept unlocked now, by the access check.
     *
     * @param  string  $key  The key's text.
     * @return TestResponse<Response>
     */
    protected function askUnlock(string $key): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['action' => 'unlock'], $this->withKey($key));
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
}
