<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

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
 * `GET /admin/refundOrders/{refundOrderId}`: one order to give money back (docs/design.md PAY-10, PAY-16,
 * SEC-59, W-15 step 2, readRefundOrder), the second step of a refund and the page that follows it until
 * it settles. While it waits for its confirmation it names the amount, the person it goes back to and
 * what goes back of each line, and offers the press that confirms it ({@see ConfirmRefundOrder}), which
 * asks a reauthentication; until then nothing moves. Once confirmed it says where the refund stands at
 * the payment company. One sent or pending with no answer, or one a later report of the company
 * contradicts, is settled by hand ({@see ShowSettleRefund}). It makes two calls: the order, and its
 * payment, which names each line's words and the payment's reference. Opened from the treasurer's queue
 * ({@see RefundOfItem::orderPage()}), it goes back to the queue, and its confirmation does too.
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
     * @param  string  $refundOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $refundOrderId): Response
    {
        $order = $this->api->readRefundOrder($refundOrderId);
        if ($order instanceof Refusal) {
            return $this->pages->refusedPage($order, 'readRefundOrder', 'Refund');
        }
        $payment = $this->api->readPayment($order->paymentId);
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPayment', 'Refund');
        }
        $words = [];
        foreach ($payment->paidLines as $paid) {
            $words[$paid->lineId] = $paid->words.' ('.$paid->invoiceReference.')';
        }

        return new Response($this->views->make('admin.money.payments.refundOrder', [
            'order' => $order,
            'payment' => $payment,
            'lineWords' => $words,
            'fromQueue' => $request->query(RefundOfItem::FROM) === RefundOfItem::QUEUE,
            'needsSettling' => $order->stuck || $order->reportedOutcome !== null,
            'mayRefund' => $this->access->holds(PermissionKey::MoneyPaymentRefund),
            'confirmKey' => $this->keys->forForm($request, self::CONFIRM_FORM),
        ])->render());
    }
}
