<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Http\Requests\Areas\ChangeAreaRequest;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Areas\ListAreasRequest;
use App\Http\Requests\Areas\RetireAreaRequest;
use App\Http\Requests\Hardware\SetHardwareLocationRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Http\Requests\Tools\ChangeToolRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Http\Requests\Tools\ListToolsRequest;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Hardware\HardwareTestCase;

/**
 * The base of the tools and areas part's operation tests, on the hardware part's base: a system admin who
 * manages access everywhere, an area's steward whose role is limited to one area, and helpers that make
 * tools, areas and readers through the operations.
 */
abstract class AreasTestCase extends HardwareTestCase
{
    /**
     * Call an operation, as the base class does, forgetting the part's form requests after it.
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
        foreach ([PagedListRequest::class, OutOfServiceMarkRequest::class, ListToolsRequest::class, CreateToolRequest::class, ChangeToolRequest::class, ListAreasRequest::class, CreateAreaRequest::class, ChangeAreaRequest::class, RetireAreaRequest::class, SetHardwareLocationRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in whose role, access at manage and nothing else, is limited to one area.
     *
     * @param  string  $areaId  The area's id.
     * @return array{personId: string, headers: array<string, string>}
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

        return ['personId' => $signedIn['person']->public_id, 'headers' => $signedIn['headers']];
    }

    /**
     * Make a tool through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $areaId  Its area; null for none.
     * @return string Its id.
     */
    protected function tool(array $as, ?string $areaId = null): string
    {
        return (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value, 'areaId' => $areaId], $as)->assertStatus(201)->json('id');
    }

    /**
     * Make an area through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $parentId  The area it goes inside; null for the top.
     * @return string Its id.
     */
    protected function area(array $as, ?string $parentId = null): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => $parentId], $as)->assertStatus(201)->json('id');
    }

    /**
     * Make areas each inside the one before, through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  int  $levels  How many, the first at the top.
     * @return list<string> Their ids, the top first.
     */
    protected function chain(array $as, int $levels): array
    {
        $ids = [];
        for ($level = 0; $level < $levels; $level++) {
            $ids[] = $this->area($as, $ids[$level - 1] ?? null);
        }

        return $ids;
    }

    /**
     * Locate a piece of hardware through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $hardwareId  The piece.
     * @param  string  $type  `tool` or `area`.
     * @param  string  $placeId  The place.
     * @return TestResponse<Response>
     */
    protected function locate(array $as, string $hardwareId, string $type, string $placeId): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$hardwareId.'/location', ['type' => $type, 'id' => $placeId], $as);
    }

    /**
     * The ids of the items of a list.
     *
     * @param  TestResponse<Response>  $response  The list's answer.
     * @return list<string>
     */
    protected function ids(TestResponse $response): array
    {
        $items = $response->assertStatus(200)->json('items');
        $this->assertIsArray($items);

        return array_values(array_map(static fn (array $item): string => (string) $item['id'], $items));
    }
}
