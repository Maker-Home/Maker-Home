<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\AddServiceUnitRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeServiceUnitRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/services/{serviceId}/units` and `PATCH /admin/services/units/{serviceUnitId}`: add a unit
 * to a service, free from then on, or change a unit's number or where it is (docs/design.md SVC-1,
 * addServiceUnit, changeServiceUnit), and go back to the service's units. A refusal, such as a number
 * another unit has, goes back to the form in the API's words, with what was typed put back.
 */
final readonly class SaveUnit
{
    /** The form's name on its page. */
    public const string FORM = 'unit';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The units page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Add the unit.
     *
     * @param  Request  $request  The form, with `number` and `location`.
     * @param  string  $serviceId  The service's id, from the path.
     */
    public function add(Request $request, string $serviceId): RedirectResponse
    {
        $added = $this->api->addServiceUnit($serviceId, new AddServiceUnitRequest(FormInput::text($request, 'number'), FormInput::text($request, 'location')));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addServiceUnit', self::FORM, $this->urls->route('admin.services.units.new', ['serviceId' => $serviceId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.services.units', ['serviceId' => $serviceId]), 'Unit '.$added->number.' was added. It is free.');
    }

    /**
     * Change the unit.
     *
     * @param  Request  $request  The form, with `number` and `location`.
     * @param  string  $serviceUnitId  The unit's id, from the path.
     */
    public function change(Request $request, string $serviceUnitId): RedirectResponse
    {
        $changed = $this->api->changeServiceUnit($serviceUnitId, new ChangeServiceUnitRequest(FormInput::text($request, 'number'), FormInput::text($request, 'location')));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeServiceUnit', self::FORM, $this->urls->route('admin.services.unit.edit', ['serviceUnitId' => $serviceUnitId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.services.units', ['serviceId' => $changed->serviceId]), 'Unit '.$changed->number.' was changed.');
    }
}
