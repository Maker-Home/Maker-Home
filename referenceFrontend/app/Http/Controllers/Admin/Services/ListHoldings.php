<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ServiceHoldingState;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/services/holdings`: who holds what (docs/design.md SVC-4, SVC-7, SVC-12,
 * listServiceHoldings): a page of the holdings, filtered by service and by where each stands today, each
 * with its holder, its service, its unit, where it stands, its last paid day and what comes next, and a
 * link to the holding. The filter's services are the API's list (listServices); a service not on file is
 * answered by the API in its own words, where the list would stand, and a state not in the list is no
 * filter. Two calls.
 */
final readonly class ListHoldings
{
    /** The page's title. */
    public const string TITLE = 'Who holds what';

    /** How many services the filter offers: the largest page the API gives. */
    private const int SERVICES_READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses the services.
     * @param  RefusalsForPeople  $refusals  The list's refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $services = $this->api->listServices(null, self::SERVICES_READ);
        if ($services instanceof Refusal) {
            return $this->pages->refusedPage($services, 'listServices', self::TITLE);
        }
        $serviceId = FormInput::query($request, 'serviceId');
        $stateText = FormInput::query($request, 'state');
        $state = $stateText === null ? null : ServiceHoldingState::tryFrom($stateText);
        $cursor = FormInput::query($request, 'cursor');
        $holdings = $this->api->listServiceHoldings($serviceId, $state, null, $cursor);

        return new Response($this->views->make('admin.services.holdings', [
            'services' => $services->items,
            'holdings' => $holdings instanceof Refusal ? null : $holdings,
            'refused' => $holdings instanceof Refusal ? $this->refusals->forPerson($holdings, 'listServiceHoldings') : null,
            'filters' => ['serviceId' => $serviceId ?? '', 'state' => $state === null ? '' : $state->value],
            'cursor' => $cursor,
        ])->render());
    }
}
