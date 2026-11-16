<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/services/{serviceId}/units/new` and `GET /admin/services/units/{serviceUnitId}/change`: the
 * form that adds a unit to a service or changes one (docs/design.md SVC-1, addServiceUnit,
 * changeServiceUnit): its number and where it is. A new one reads its service, for the title
 * (readService); a change reads the unit (readServiceUnit). One call each. The units page opens it in a
 * modal, and it is a page of its own with script off.
 */
final readonly class ShowUnitForm
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The form for a new unit.
     *
     * @param  string  $serviceId  The service's id, from the path.
     */
    public function add(string $serviceId): Response
    {
        $service = $this->api->readService($serviceId);
        if ($service instanceof Refusal) {
            return $this->pages->refusedPage($service, 'readService', 'Add a unit');
        }

        return new Response($this->views->make('admin.services.unitForm', ['serviceId' => $service->id, 'serviceName' => $service->name, 'unit' => null])->render());
    }

    /**
     * The form that changes a unit.
     *
     * @param  string  $serviceUnitId  The unit's id, from the path.
     */
    public function change(string $serviceUnitId): Response
    {
        $read = $this->api->readServiceUnit($serviceUnitId);
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readServiceUnit', 'Change the unit');
        }

        return new Response($this->views->make('admin.services.unitForm', ['serviceId' => $read->unit->serviceId, 'serviceName' => null, 'unit' => $read->unit])->render());
    }
}
