<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Hardware\ChangeHardwareRequest;
use App\Http\Requests\Hardware\ListHardwareRequest;
use App\Http\Requests\Hardware\SetHardwareScreenRequest;
use App\Http\Requests\Hardware\StartHardwareDemonstrationRequest;
use App\Http\Requests\Hardware\UnlockHardwareRequest;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\SignInSession;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\DeviceKeys;

/**
 * The base of the hardware part's integration and operation tests, on the integration keys part's base:
 * a person acting, reauthentications the test gives, real callers and the real permission function over real
 * roles, and each call a request of its own. A hardware's key works from the address the test
 * calls from.
 */
abstract class HardwareTestCase extends IntegrationKeysTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The keys' service holds the announcer this test bound, and the hardware's holds the keys'.
        foreach ([HardwareService::class, HardwareAnswers::class] as $holdsKeys) {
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
        foreach ([ListHardwareRequest::class, AddHardwareRequest::class, ChangeHardwareRequest::class, SetHardwareScreenRequest::class, StartHardwareDemonstrationRequest::class, UnlockHardwareRequest::class] as $formRequest) {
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
