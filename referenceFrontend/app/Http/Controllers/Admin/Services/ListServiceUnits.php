<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\ServiceHolding;
use App\ApiClient\ServiceHoldingList;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/services/{serviceId}/units`: a service's units (docs/design.md SVC-1, SVC-12): the service
 * (readService), a page of its units, retired ones among them (listServiceUnits), each with its number,
 * where it is and whether it is free, held or retired, and for a held one who holds it. Who holds each is
 * read from the service's holdings (listServiceHoldings for the service, to the end of its pages), only
 * where the person may list holdings: a holding whose unit was not yet found empty holds it. Add a unit,
 * Change and Retire are drawn where the person may manage units. Two calls, and the pages of holdings.
 */
final readonly class ListServiceUnits
{
    /** How many holdings one call reads: the largest page the API gives. */
    private const int HOLDINGS_READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The holdings' refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     * @param  string  $serviceId  The service's id, from the path.
     */
    public function __invoke(Request $request, string $serviceId): Response
    {
        $service = $this->api->readService($serviceId);
        if ($service instanceof Refusal) {
            return $this->pages->refusedPage($service, 'readService', 'Units');
        }
        $cursor = FormInput::query($request, 'cursor');
        $units = $this->api->listServiceUnits($serviceId, $cursor);
        if ($units instanceof Refusal) {
            return $this->pages->refusedPage($units, 'listServiceUnits', 'Units of '.$service->name);
        }
        $holders = $this->access->holds(PermissionKey::MembersServiceHoldingList) && $units->items !== [] ? $this->holders($serviceId) : null;

        return new Response($this->views->make('admin.services.units', [
            'service' => $service,
            'units' => $units,
            'cursor' => $cursor,
            'holders' => $holders,
            'mayManage' => $this->access->holds(PermissionKey::MembersServiceUnitManage),
        ])->render());
    }

    /**
     * The holding that holds each unit, by the unit's id: of the service's holdings, each whose unit was
     * not yet found empty, the latest where two name one unit.
     *
     * @param  string  $serviceId  The service's id.
     * @return array<string, ServiceHolding>|ShownRefusal The holdings by unit; the refusal of a page of them.
     */
    private function holders(string $serviceId): array|ShownRefusal
    {
        $held = [];
        $cursor = null;
        do {
            $page = $this->api->listServiceHoldings($serviceId, null, null, $cursor, self::HOLDINGS_READ);
            if (! $page instanceof ServiceHoldingList) {
                return $this->refusals->forPerson($page, 'listServiceHoldings');
            }
            foreach ($page->items as $holding) {
                if ($holding->unit !== null && $holding->unitReleasedAt === null) {
                    $held[$holding->unit->id] = $holding;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $held;
    }
}
