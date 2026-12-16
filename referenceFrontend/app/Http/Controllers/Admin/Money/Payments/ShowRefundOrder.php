<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\TaskListKey;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\TaskListWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/refund-orders/{refundOrderId}`: one order to give money back (docs/design.md PAY-10, PAY-16,
 * SEC-59, W-15 step 2, readRefundOrder), the second step of a refund and the page that follows it until
 * it settles. While it waits for its confirmation it names the amount, the person it goes back to and
 * what goes back of each line, and offers the press that confirms it ({@see ConfirmRefundOrder}), which
 * asks a reauthentication; until then nothing moves. Once confirmed it says where the refund stands at
 * the payment company. One sent or pending with no answer, or one a later report of the company
 * contradicts, is settled by hand ({@see ShowSettleRefund}). It makes two calls: the order, and its
 * payment, which names each line's words and the payment's reference; and with them, where the page was
 * opened from the list of stuck refunds, the order's neighbors there.
 *
 * The order has no field of its own, so its page stands under the record head with no Save: its acts stand
 * in More. Opened from the list of stuck refunds, whose address its link carries ({@see StuckRefundList}),
 * it steps through the list (readRefundOrderNeighbors). Opened from the treasurer's task list
 * ({@see RefundOfItem::orderPage()}), Back alone goes back to the task list, and its confirmation does too.
 * Opened from another page of the site, as its payment's, Back alone leads there, its address kept
 * ({@see OpenedFrom}); opened any other way, Back alone leads to its payment.
 */
final readonly class ShowRefundOrder
{
    /** The confirmation's form on the page, as its refusal names it. */
    public const string CONFIRM_FORM = 'confirmRefund';

    /** The parts the confirmation redraws (public/assets/parts.js): every part, where the refund stands first. */
    public const string ACTS = 'refundActs refundHead refundFacts';

    /** The parts Settle manually redraws once it is saved: every part, the head first. */
    public const string HEAD = 'refundHead refundActs refundFacts';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the confirmation carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The task list and the payment, for Back alone.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`, or the task list.
     * @param  string  $refundOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $refundOrderId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $order = $this->pool->readRefundOrder($refundOrderId)->answer();
        if ($order instanceof Refusal) {
            return $this->pages->refusedPage($order, 'readRefundOrder', 'Refund');
        }
        $payment = $this->pool->readPayment($order->paymentId)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPayment', 'Refund');
        }
        // The neighbors are read once the order is given, and only where the list of stuck refunds opened it.
        $steps = $this->stepping->steps($request, StuckRefundList::ROUTE, StuckRefundList::OPERATION, $refundOrderId, 'admin.refundOrders.show', 'refundOrderId');
        $fromTaskList = $request->query(RefundOfItem::FROM) === RefundOfItem::TASK_LIST;
        $words = [];
        foreach ($payment->paidLines as $paid) {
            $words[$paid->lineId] = $paid->words.' ('.$paid->invoiceReference.')';
        }

        return new Response($this->views->make('admin.money.payments.refundOrder', [
            'order' => $order,
            'payment' => $payment,
            'lineWords' => $words,
            'steps' => $steps ?? ($fromTaskList
                ? Steps::backAlone(RefundOfItem::taskList($this->urls), TaskListWords::title(TaskListKey::PaymentsWithNoMember, 2))
                : OpenedFrom::backAlone($request, $this->urls->route('admin.payments.show', ['paymentId' => $order->paymentId]), 'Payment '.$payment->reference)),
            'kept' => OpenedFrom::kept($request),
            'needsSettling' => $order->stuck || $order->reportedOutcome !== null,
            'confirmKey' => $this->keys->forForm($request, self::CONFIRM_FORM),
        ])->render());
    }
}
