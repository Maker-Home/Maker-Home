<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/discountCodes`: the Discount codes page (docs/design.md PAY-17, listDiscountCodes): every
 * code, ended ones included, the newest first, a page of the API's list at a time: the code, what it is,
 * what it takes off and of which type of line, its uses against its limit, its days, and its status today.
 * Each leads to its own page. Create a discount code is drawn disabled for a person who may not manage
 * codes. It makes one call.
 */
final readonly class ListDiscountCodes
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationDays $days,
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
        $codes = $this->api->listDiscountCodes($cursor);
        if ($codes instanceof Refusal) {
            return $this->pages->refusedPage($codes, 'listDiscountCodes', 'Discount codes');
        }

        return new Response($this->views->make('admin.money.discountCodes.index', [
            'codes' => $codes,
            'cursor' => $cursor,
            'today' => $this->days->today(),
            'mayManage' => $this->access->holds(PermissionKey::MoneyDiscountCodeManage),
        ])->render());
    }
}
