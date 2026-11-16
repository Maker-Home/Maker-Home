<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/services`: the Services page (docs/design.md SVC-1, SVC-3, SVC-7): a page of the API's list
 * (listServices), which gives a person who may manage services every one, those not offered among them.
 * Each service shows its prices, who may take it, its grace, whether it is offered, and for one with
 * numbered units how many are free. Add a service and Change are drawn where the person may manage
 * services, Units where they may see units, and Who holds what where they may list holdings. One call.
 */
final readonly class ListServices
{
    /** The page's title. */
    public const string TITLE = 'Services';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $services = $this->api->listServices($cursor);
        if ($services instanceof Refusal) {
            return $this->pages->refusedPage($services, 'listServices', self::TITLE);
        }

        return new Response($this->views->make('admin.services.index', [
            'services' => $services,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::MoneyServiceManage),
            'seesUnits' => $this->access->holds(PermissionKey::MembersServiceUnitView),
            'listsHoldings' => $this->access->holds(PermissionKey::MembersServiceHoldingList),
        ])->render());
    }
}
