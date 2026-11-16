<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments`: the Payments page (docs/design.md PAY-5, ADM-1, listPayments), the newest
 * first, a page of the API's list at a time. The one filter the operation takes is its payer, which a
 * person's account page sets (`personId`); a payment leads to its own page. The page also opens a charge
 * by its id, as a line of the system log names a stuck one (PAY-16). It makes one call.
 */
final readonly class ListPayments
{
    /** The pattern an id of the API keeps. */
    public const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the payer and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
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
            'chargeNotAnId' => FormInput::query($request, 'chargeNotAnId') !== null,
        ])->render());
    }
}
