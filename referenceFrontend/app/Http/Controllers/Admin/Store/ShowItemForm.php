<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\TaxClass;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/new` and `GET /admin/store/{itemId}/edit`: the form that adds an item or edits one
 * (docs/design.md SVC-1, SVC-3, POR-20, PAY-18): its name and description, whether it is a donation, who can
 * buy it, whether it has numbered units, its prices, its grace in days, its tax class and whether it is
 * offered in the Store. Whether it is a donation and whether it has numbered units are asked of a new one
 * alone, since they never change. Every amount is in the organization's currency, read from the
 * organization. The tax class is asked only while at least one class of the table is taxed (PAY-65, PAY-66),
 * and never of a donation. It is drawn disabled, with the kit's sentence, for a person who may not set it:
 * with its classes where they may read the table (readTaxTable), and empty where they may not. An
 * item with numbered units, or a new one, also has the plans that include its units without charge (SVC-11),
 * each row's plan chosen from the plans `listPlans` gives, read once. An edit starts from the item as readItem gives it. The list opens it in a modal, and
 * it is a page of its own with script off.
 */
final readonly class ShowItemForm
{
    /** The most plans the rows of included units offer: the largest page the API gives. */
    private const int PLANS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The tax table's refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationTime $organization,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  ?string  $itemId  The item edited, from the path; null for a new one.
     */
    public function __invoke(?string $itemId = null): Response
    {
        $item = null;
        if ($itemId !== null) {
            $item = $this->api->readItem($itemId);
            if ($item instanceof Refusal) {
                return $this->pages->refusedPage($item, 'readItem', 'Edit item');
            }
        }
        $classes = null;
        $classesRefusal = null;
        if ($item?->donation !== true) {
            if ($this->access->holds(PermissionKey::MoneyTaxTableManage) || $this->access->holds(PermissionKey::MoneyTaxTableView)) {
                $table = $this->api->readTaxTable();
                if ($table instanceof Refusal) {
                    $classesRefusal = $this->refusals->forPerson($table, 'readTaxTable');
                } elseif (array_any($table->classes, static fn (TaxClass $class): bool => $class->taxed)) {
                    $classes = $table->classes;
                }
            } else {
                $classes = [];
            }
        }

        $plans = null;
        $plansRefusal = null;
        if ($item === null || $item->numbered) {
            $listed = $this->api->listPlans(null, self::PLANS);
            if ($listed instanceof Refusal) {
                $plansRefusal = $this->refusals->forPerson($listed, 'listPlans');
            } else {
                $plans = $listed->items;
            }
        }

        return new Response($this->views->make('admin.store.form', [
            'item' => $item,
            'currency' => $this->organization->organization()?->currency,
            'classes' => $classes,
            'classesRefusal' => $classesRefusal,
            'mayTax' => $this->access->holds(PermissionKey::MoneyTaxTableManage),
            'plans' => $plans,
            'plansRefusal' => $plansRefusal,
        ])->render());
    }
}
