<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/services/units/{serviceUnitId}`: retire a unit (docs/design.md SVC-1,
 * retireServiceUnit): it is never free again and its number may be given to another. A held unit is
 * refused in the API's words, on the unit's page. Back to the service's units.
 */
final readonly class RetireUnit
{
    /** The form's name on the unit's page. */
    public const string FORM = 'retireUnit';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The unit's page and the units page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $serviceUnitId  The unit's id, from the path.
     */
    public function __invoke(Request $request, string $serviceUnitId): RedirectResponse
    {
        $retired = $this->api->retireServiceUnit($serviceUnitId);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireServiceUnit', self::FORM, $this->urls->route('admin.services.unit', ['serviceUnitId' => $serviceUnitId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.services.units', ['serviceId' => $retired->serviceId]), 'Unit '.$retired->number.' was retired. It is not given out again.');
    }
}
