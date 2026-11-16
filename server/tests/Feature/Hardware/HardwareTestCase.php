<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Requests\Hardware\ChangeHardwareRequest;
use App\Http\Requests\Hardware\ListHardwareRequest;
use App\Http\Requests\Hardware\SetHardwareDemonstrationRequest;
use App\Http\Requests\Hardware\SetHardwareScreenRequest;
use App\Http\Requests\Hardware\SetUpHardwareRequest;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\SignInSession;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;
use Tests\Support\Hardware\BuildingNetwork;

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
        foreach ([ListHardwareRequest::class, AddHardwareRequest::class, ChangeHardwareRequest::class, SetUpHardwareRequest::class, SetHardwareScreenRequest::class, SetHardwareDemonstrationRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * An admin who manages the hardware: the access area at manage, and nothing else.
     *
     * @return array{personId: string, headers: array<string, string>, session: SignInSession, person: Person, grant: RoleGrant, role: Role}
     */
    protected function manager(): array
    {
        return $this->admin([Area::Access->value => Level::Manage]);
    }

    /**
     * Add a reader through the operation, not set up yet.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $name  What it is called; a name of its own where none is given.
     * @return array{id: string, code: string}
     */
    protected function addReader(array $as, ?string $name = null): array
    {
        $response = $this->callOperation('POST', '/api/v1/hardware', ['name' => $name ?? 'Reader '.$this->ids->next()->value, 'type' => 'reader'], $as);
        $response->assertStatus(201);

        return ['id' => (string) $response->json('hardware.id'), 'code' => (string) $response->json('setUp.code')];
    }

    /**
     * Hand in a set-up code, as hardware does.
     *
     * @param  string  $code  The code.
     * @return TestResponse<Response>
     */
    protected function handIn(string $code): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/hardwareKeys', ['code' => $code]);
    }

    /**
     * A reader added and set up through the operations: its id and its key.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $name  What it is called; a name of its own where none is given.
     * @return array{id: string, key: string}
     */
    protected function reader(array $as, ?string $name = null): array
    {
        $added = $this->addReader($as, $name);
        $handedIn = $this->handIn($added['code'])->assertStatus(201);

        return ['id' => $added['id'], 'key' => (string) $handedIn->json('key')];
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
