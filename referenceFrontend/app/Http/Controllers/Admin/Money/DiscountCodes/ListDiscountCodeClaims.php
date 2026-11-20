<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/discountCodes/{discountCodeId}/claims`: every claim of a discount code, released ones
 * included, the newest first, a page of the API's list at a time, or only those of one order (docs/design.md
 * PAY-17, ADM-1, listDiscountCodeClaims), so a claim stranded by an order that never ended is found
 * however old it is. It is drawn from what the list declares ({@see DiscountCodeClaimList}): its address
 * is read by the list's reader, and the API is asked with that, paged by its cursor. Over the claims
 * stands the list's bar ({@see ListBars}), whose reader takes the code's id from the path, which every address it builds carries: one
 * form with Order, sent by its one Apply, then Clear all. An address the reader had to mend is answered
 * with a redirect to the address as mended before anything is read. A refusal is shown above the rows in
 * the API's words, on a page answered with the status that refusal has on every screen
 * ({@see AdminAnswers::statusOf()}). A claim that counts offers Release, drawn disabled for a person who
 * may not manage codes. It is the Claims tab of the code, under the code's head with its title, status, Edit
 * and End now, as its page draws them ({@see ShowDiscountCode}), so it reads the code (readDiscountCode) and
 * then its claims: two calls.
 */
final readonly class ListDiscountCodeClaims
{
    /**
     * @param  DiscountCodeClaimList  $claims  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  Factory  $views  Blade.
     * @param  ApiClient  $api  The code, for its head.
     * @param  OrganizationDays  $days  Today, for its status.
     * @param  AdminAnswers  $pages  The page when the API refuses the code.
     */
    public function __construct(
        private DiscountCodeClaimList $claims,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private ApiClient $api,
        private OrganizationDays $days,
        private AdminAnswers $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `orderReference` and the page's cursor.
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId): Response|RedirectResponse
    {
        $list = $this->lists->named(DiscountCodeClaimList::ROUTE);
        $code = [DiscountCodeClaimList::PARAMETER => $discountCodeId];
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all(), $code));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $read = $this->api->readDiscountCode($discountCodeId);
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readDiscountCode', 'Discount code');
        }
        $claims = $this->claims->page($discountCodeId, $query);
        $refusal = $claims instanceof Refusal ? $this->refusals->forPerson($claims, 'listDiscountCodeClaims') : null;

        return new Response($this->views->make('admin.money.discountCodes.claims', [
            'discountCodeId' => $discountCodeId,
            'code' => $read,
            'today' => $this->days->today(),
            'claims' => $claims instanceof Refusal ? null : $claims,
            'refusal' => $refusal,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => [...$code, ...$query->withoutPage()],
            'mayManage' => $this->access->holds(PermissionKey::MoneyDiscountCodeManage),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
