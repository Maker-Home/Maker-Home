<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiPool;
use App\ApiClient\LedgerPayoutOrderState;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/creditPayouts/{creditPayoutOrderId}`: one order to pay a person's credit out to them
 * (docs/design.md PAY-41, SEC-59, readCreditPayoutOrder), the second step of a payout. While it waits it
 * names the amount, the person and how it is paid, and offers the press that confirms the money was
 * handed over ({@see ConfirmPayout}), which asks a reauthentication; until then nothing is spent. Once
 * confirmed, or lapsed, it says so. It makes one call, and two when opened from the person's account.
 *
 * The order has no field of its own, so its page stands under the record head with no Save, and Confirm
 * the payout stands in More. Opened from the person's account, whose address its row carries as the list's
 * ({@see PayoutOrderList}), it steps through the person's orders (readCreditPayoutOrderNeighbors), read once
 * the order is given, and Back leads to the account as it was. Opened from another page of the site, Back
 * alone leads there, its address kept ({@see OpenedFrom}); opened any other way, Back alone leads to the
 * person's account.
 */
final readonly class ShowPayoutOrder
{
    /** The confirmation's form on the page, as its refusal names it. */
    public const string CONFIRM_FORM = 'confirmPayout';

    /** The parts the confirmation redraws (public/assets/parts.js): every part, what waits first. */
    public const string ACTS = 'payoutActs payoutHead payoutFacts';

    /** What Back says where the page leads back to the person's account. */
    public const string BACK_TO = 'their account';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the confirmation carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the person's orders.
     * @param  UrlGenerator  $urls  The person's account, for Back alone.
     * @param  CurrentPerson  $access  Whether the person may confirm, so a refusal is drawn where the box is not.
     */
    public function __construct(
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $creditPayoutOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $creditPayoutOrderId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $order = $this->pool->readCreditPayoutOrder($creditPayoutOrderId)->answer();
        if ($order instanceof Refusal) {
            return $this->pages->refusedPage($order, 'readCreditPayoutOrder', 'Credit payout');
        }

        return new Response($this->views->make('admin.money.accounts.payoutOrder', [
            'order' => $order,
            'confirmKey' => $this->keys->forForm($request, self::CONFIRM_FORM),
            // Confirm's box is not drawn for an order that no longer waits, nor for a person who may not confirm it (its line is then disabled), so its refusal stands as a notice.
            'confirmRefusedAsNotice' => ! ($order->state === LedgerPayoutOrderState::Waiting && $this->access->mayCall('confirmCreditPayout')),
            // The neighbors are read once the order is given, and only where the person's account opened it.
            'steps' => self::toTheAccount($this->stepping->steps($request, PayoutOrderList::ROUTE, PayoutOrderList::OPERATION, $creditPayoutOrderId, 'admin.creditPayouts.show', 'creditPayoutOrderId'))
                ?? OpenedFrom::backAlone($request, $this->urls->route(PayoutOrderList::ROUTE, ['personId' => $order->payer->id]), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }

    /**
     * The steps through the person's orders, Back named as where it leads: the account, which is no list to
     * the person reading.
     *
     * @param  ?Steps  $steps  The steps, where the account opened the page.
     */
    private static function toTheAccount(?Steps $steps): ?Steps
    {
        return $steps === null ? null : new Steps($steps->back, $steps->previous, $steps->previousName, $steps->next, $steps->nextName, $steps->place, $steps->inList, $steps->fromList, self::BACK_TO);
    }
}
