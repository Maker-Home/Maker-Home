<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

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
 * `GET /admin/discountCodes/{discountCodeId}/claims`: every claim of a discount code, released ones
 * included, the newest first, a page of the API's list at a time, or only those of one order, the
 * operation's one filter (docs/design.md PAY-17, listDiscountCodeClaims), so a claim stranded by an order
 * that never ended is found however old it is. A claim that counts offers Release, drawn disabled for a
 * person who may not manage codes. It makes one call.
 */
final readonly class ListDiscountCodeClaims
{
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
     * @param  Request  $request  The request, with `orderReference` and the page's cursor.
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId): Response
    {
        $order = FormInput::query($request, 'orderReference');
        $cursor = FormInput::query($request, 'cursor');
        $claims = $this->api->listDiscountCodeClaims($discountCodeId, $order, $cursor);
        if ($claims instanceof Refusal) {
            return $this->pages->refusedPage($claims, 'listDiscountCodeClaims', 'Claims');
        }

        return new Response($this->views->make('admin.money.discountCodes.claims', [
            'discountCodeId' => $discountCodeId,
            'claims' => $claims,
            'orderReference' => $order,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::MoneyDiscountCodeManage),
        ])->render());
    }
}
