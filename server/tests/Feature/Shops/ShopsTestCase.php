<?php

declare(strict_types=1);

namespace Tests\Feature\Shops;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Http\Requests\Areas\ChangeAreaRequest;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Areas\ListAreasRequest;
use App\Http\Requests\Hardware\SetHardwareLocationRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Shops\ChangeShopRequest;
use App\Http\Requests\Shops\CreateShopRequest;
use App\Http\Requests\Shops\OutOfServiceMarkRequest;
use App\Http\Requests\Tools\ChangeToolRequest;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Http\Requests\Tools\ListToolsRequest;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Hardware\HardwareTestCase;

/**
 * The base of the shops, tools and areas part's operation tests, on the hardware part's base: a system
 * admin who manages access everywhere, a shop steward whose role is limited to one shop, and helpers that
 * make shops, tools, areas and readers through the operations.
 */
abstract class ShopsTestCase extends HardwareTestCase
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
        foreach ([PagedListRequest::class, CreateShopRequest::class, ChangeShopRequest::class, OutOfServiceMarkRequest::class, ListToolsRequest::class, CreateToolRequest::class, ChangeToolRequest::class, ListAreasRequest::class, CreateAreaRequest::class, ChangeAreaRequest::class, SetHardwareLocationRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in whose role, access at manage and nothing else, is limited to one shop.
     *
     * @param  string  $shopId  The shop's id.
     * @return array{personId: string, headers: array<string, string>}
     */
    protected function steward(string $shopId): array
    {
        $signedIn = $this->callers->admin();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::Manage : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, null, new HoldingLimit(HoldingLimitType::Shop, $shopId)));

        return ['personId' => $signedIn['person']->public_id, 'headers' => $signedIn['headers']];
    }

    /**
     * Make a shop through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return string Its id.
     */
    protected function shop(array $as): string
    {
        return (string) $this->callOperation('POST', '/api/v1/shops', ['name' => 'Shop '.$this->ids->next()->value], $as)->assertStatus(201)->json('id');
    }

    /**
     * Make a tool through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $shopId  Its shop; null for none.
     * @param  ?string  $areaId  Its area; null for none.
     * @return string Its id.
     */
    protected function tool(array $as, ?string $shopId = null, ?string $areaId = null): string
    {
        return (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value, 'shopId' => $shopId, 'areaId' => $areaId], $as)->assertStatus(201)->json('id');
    }

    /**
     * Make an area through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $shopId  Its shop; null for none.
     * @param  bool  $outsideDoor  Whether it is an outside door.
     * @return string Its id.
     */
    protected function area(array $as, ?string $shopId = null, bool $outsideDoor = false): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'shopId' => $shopId, 'outsideDoor' => $outsideDoor], $as)->assertStatus(201)->json('id');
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
        return $this->callOperation('PUT', '/api/v1/hardware/'.$hardwareId.'/location', ['type' => $type, 'id' => $placeId], $as);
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
