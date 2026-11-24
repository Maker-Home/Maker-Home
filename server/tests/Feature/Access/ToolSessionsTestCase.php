<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Http\Requests\Access\EndToolSessionRequest;
use App\Http\Requests\Access\ListToolSessionsRequest;
use App\Http\Requests\Hardware\SetHardwareLocationRequest;
use App\Http\Requests\Tools\ChangeToolRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Models\Access\ToolSession;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tool sessions' tests (docs/design.md ACC-9), on the access part's base, every step
 * real: an admin who manages access makes tools and readers through the operations, and locates each
 * reader at its tool; a person's scan is a real badge's code checked by the real check; the clock is
 * stopped, and a test moves it.
 */
abstract class ToolSessionsTestCase extends AccessTestCase
{
    /** @var array{person: Person, headers: array<string, string>, grant: RoleGrant} The admin who makes the tools and readers, and sees names. */
    protected array $manager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->manager = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Members->value => Level::View]);
    }

    /**
     * Call an operation, as the base class does, forgetting this part's form requests after it.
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
        foreach ([EndToolSessionRequest::class, ListToolSessionsRequest::class, CreateToolRequest::class, ChangeToolRequest::class, SetHardwareLocationRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Make a tool through the operation.
     *
     * @param  array<string, mixed>  $fields  Its fields beside its name.
     * @return string Its id.
     */
    protected function tool(array $fields = []): string
    {
        return (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value, ...$fields], $this->manager['headers'])->assertStatus(201)->json('id');
    }

    /**
     * A reader set up through the operations and located at a place.
     *
     * @param  string  $placeId  The tool or the area.
     * @param  string  $type  `tool` or `area`.
     * @return array{id: string, key: string, headers: array<string, string>}
     */
    protected function readerAt(string $placeId, string $type = 'tool'): array
    {
        $reader = $this->setUpReader($this->manager['headers']);
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$reader['id'].'/location', ['type' => $type, 'id' => $placeId], $this->manager['headers'])->assertStatus(200);

        return $reader;
    }

    /**
     * A person's badge scanned at a reader.
     *
     * @param  Person  $person  Whose badge.
     * @param  array{headers: array<string, string>}  $reader  The reader.
     * @return TestResponse<Response>
     */
    protected function scan(Person $person, array $reader): TestResponse
    {
        return $this->check($this->codeOf($person), $reader['headers'])->assertStatus(200);
    }

    /**
     * A reader's end of a session.
     *
     * @param  string  $sessionId  The session's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    protected function end(string $sessionId, array $headers, array $body = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/toolSessions/'.$sessionId.'/end', $body, $headers);
    }

    /**
     * A session as stored, by its public id.
     *
     * @param  string  $id  The public id.
     */
    protected function storedSession(string $id): ToolSession
    {
        return $this->stored(ToolSession::class)->where('public_id', $id)->firstOrFail();
    }

    /**
     * How many sessions are stored.
     */
    protected function sessionCount(): int
    {
        return $this->stored(ToolSession::class)->count();
    }

    /**
     * A tool as stored, by its public id.
     *
     * @param  string  $id  The public id.
     */
    protected function toolOf(string $id): Tool
    {
        return $this->stored(Tool::class)->where('public_id', $id)->firstOrFail();
    }

    /**
     * The read of a tool, as the admin reads it.
     *
     * @param  string  $id  The tool's id.
     * @return TestResponse<Response>
     */
    protected function readTool(string $id): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/tools/'.$id, headers: $this->manager['headers'])->assertStatus(200);
    }

    /**
     * The read of a piece of hardware, as the admin reads it.
     *
     * @param  string  $id  The piece's id.
     * @return TestResponse<Response>
     */
    protected function readHardware(string $id): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/hardware/'.$id, headers: $this->manager['headers'])->assertStatus(200);
    }

    /**
     * A person signed in whose role, access at manage and nothing else, is limited to one area.
     *
     * @param  string  $areaId  The area's id.
     * @return array{person: Person, headers: array<string, string>}
     */
    protected function steward(string $areaId): array
    {
        $signedIn = $this->callers->admin();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::Manage : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $areaId)));

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers']];
    }
}
