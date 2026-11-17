<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\Http\Controllers\Admin\Reports\ListViews;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments`: the Payments page (docs/design.md PAY-5, ADM-1, listPayments), the newest
 * first, a page of the API's list at a time. The one filter the operation takes is its payer, which a
 * person's account page sets (`personId`); a payment leads to its own page. The page leads to the stuck
 * charges and refunds ({@see ListStuckCharges}, {@see ListStuckRefunds}). It makes one call. Its header
 * offers Saved views and Export of the report `paymentList` ({@see REPORT}), which takes the payer by the
 * same name. Opened with one of the caller's views of it ({@see ListViews::VIEW}), it reads the view and
 * goes to the list of the view's payer.
 */
final readonly class ListPayments
{
    /** The pattern an id of the API keeps. */
    public const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /** The report that takes this list's filter. */
    public const string REPORT = 'paymentList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  ListViews  $listViews  The saved view the list is opened with.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private ListViews $listViews,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the payer and the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $view = $this->listViews->opened($request, self::REPORT, 'Payments');
        if ($view instanceof Response) {
            return $view;
        }
        if ($view instanceof SavedView) {
            $payer = $view->parameters['personId'] ?? null;

            return new RedirectResponse($this->urls->route('admin.payments.index', $payer !== null && preg_match(self::ID, $payer) === 1 ? ['personId' => $payer] : []), 303);
        }
        $personId = FormInput::query($request, 'personId');
        $personId = $personId !== null && preg_match(self::ID, $personId) === 1 ? $personId : null;
        $cursor = FormInput::query($request, 'cursor');
        $payments = $this->api->listPayments($personId, $cursor);
        if ($payments instanceof Refusal) {
            return $this->pages->refusedPage($payments, 'listPayments', 'Payments');
        }

        return new Response($this->views->make('admin.money.payments.index', [
            'payments' => $payments,
            'personId' => $personId,
            'cursor' => $cursor,
        ])->render());
    }
}
