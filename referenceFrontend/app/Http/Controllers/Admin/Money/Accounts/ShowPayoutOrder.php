<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/creditPayouts/{creditPayoutOrderId}`: one order to pay a person's credit out to them
 * (docs/design.md PAY-41, SEC-59, readCreditPayoutOrder), the second step of a payout. While it waits it
 * names the amount, the person and how it is paid, and offers the press that confirms the money was
 * handed over ({@see ConfirmPayout}), which asks a reauthentication; until then nothing is spent. Once
 * confirmed, or lapsed, it says so. It makes one call.
 */
final readonly class ShowPayoutOrder
{
    /** The confirmation's form on the page, as its refusal names it. */
    public const string CONFIRM_FORM = 'confirmPayout';

    /** The parts the confirmation redraws (public/assets/parts.js): every part, what waits first. */
    public const string ACTS = 'payoutActs payoutHead payoutFacts';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  IdempotencyKeys  $keys  The key the confirmation carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $creditPayoutOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $creditPayoutOrderId): Response
    {
        $order = $this->api->readCreditPayoutOrder($creditPayoutOrderId);
        if ($order instanceof Refusal) {
            return $this->pages->refusedPage($order, 'readCreditPayoutOrder', 'Credit payout');
        }

        return new Response($this->views->make('admin.money.accounts.payoutOrder', [
            'order' => $order,
            'mayConfirm' => $this->access->holds(PermissionKey::MoneyCreditPayOut),
            'confirmKey' => $this->keys->forForm($request, self::CONFIRM_FORM),
        ])->render());
    }
}
