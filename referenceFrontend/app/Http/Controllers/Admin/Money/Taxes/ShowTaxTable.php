<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/taxes`: the Tax rates page (docs/design.md PAY-65 to PAY-72, readTaxTable): that nothing is
 * taxed until a class is taxed and one of its rates is in force; each class, taxed or not, on whose advice,
 * with every rate of its taxes, the day each starts and whether it is in force today; the class each type
 * of invoice line is in; and the class each service's lines are set apart in, read from the services
 * (listItems), which give it only to a person who may manage services, so for anyone else the page
 * says so in place of the services. It offers Add a class, Edit and Add a rate on each class, and Edit
 * on each type and service, each a form in a modal, drawn disabled for a person who may not manage the
 * table. It makes one call,
 * and a second, the services, for a person who may manage them.
 */
final readonly class ShowTaxTable
{
    /** The part each form's save redraws (public/assets/parts.js): the whole table, under the head. */
    public const string TABLE = 'taxTable';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today.
     * @param  RefusalsForPeople  $refusals  A refused list of services, as the page shows it.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private RefusalsForPeople $refusals,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $table = $this->api->readTaxTable();
        if ($table instanceof Refusal) {
            return $this->pages->refusedPage($table, 'readTaxTable', 'Tax rates');
        }
        $items = null;
        if ($this->access->holds(PermissionKey::MoneyItemManage)) {
            $read = $this->api->listItems();
            $items = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listItems') : $read;
        }

        return new Response($this->views->make('admin.money.taxes.index', [
            'table' => $table,
            'items' => $items,
            'today' => $this->days->today(),
            'mayManage' => $this->access->holds(PermissionKey::MoneyTaxTableManage),
        ])->render());
    }
}
