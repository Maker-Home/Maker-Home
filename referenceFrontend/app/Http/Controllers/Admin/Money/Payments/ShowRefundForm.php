<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerPaidLine;
use App\ApiClient\LedgerPayment;
use App\ApiClient\Money;
use App\ApiClient\PaymentInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PaymentIncludes;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments/{paymentId}/refund`: the first step of a refund (PAY-10, W-15
 * step 2, W-123 step 3, orderRefund): the amount, whole or part, why, and where the admin chooses, what
 * goes back of each line the payment paid. For a refund that may give back the whole of a term's dues
 * it asks whether the member's paid-through day moves back, with no chosen. Nothing moves on
 * this step: the next page names the amount and the person, and the money goes back only once that is
 * confirmed ({@see ShowRefundOrder}). A payment waiting for the treasurer's decision paid no line, so
 * its refund is of its credit alone, and the form asks only the amount and why.
 *
 * Each line of the receipt names its type, so the form knows which are a membership's dues from the
 * payment alone. A modal shows it; it is a page of its own with script off.
 *
 * Opened from a task of the treasurer's list for a refund of a canceled session that was not made, it
 * holds the amount owed and the item's lines, which it sends as the refund's lines, and asks neither
 * what goes back of each line nor about a paid-through day ({@see RefundOfItem}). It reads the payment's
 * item first and keeps only the lines the item names; where none is left it is the payment's plain form,
 * with a notice that the refund is not waiting.
 */
final readonly class ShowRefundForm
{
    /** The form's name on its page. */
    public const string FORM = 'refund';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The key the order carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): Response
    {
        $this->access->token();
        $payment = $this->pool->readPayment($paymentId, PaymentInclude::PaidLines->value)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPayment', 'Refund');
        }
        // The form offers every line the payment paid.
        $paidLines = PaymentIncludes::paidLines($this->pool, $payment);
        if ($paidLines instanceof Refusal) {
            return $this->pages->refusedPage($paidLines, 'listPaymentPaidLines', 'Refund');
        }

        $named = ! $payment->awaitingDecision && RefundOfItem::named($request);
        $fromItem = $named ? RefundOfItem::of($request, $paidLines, RefundOfItem::owedOf($this->api, $paymentId)) : null;

        return new Response($this->views->make('admin.money.payments.refund', [
            'payment' => $payment,
            'paidLines' => $paidLines,
            'upTo' => self::upTo($payment),
            'fromItem' => $fromItem,
            'itemGone' => $named && $fromItem === null,
            'dues' => $payment->awaitingDecision || $fromItem !== null ? [] : self::duesLines($paidLines),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }

    /**
     * The most a refund may give back: what is left of the credit of a payment waiting for a decision,
     * and otherwise what its refunds have not given back yet.
     *
     * @param  LedgerPayment  $payment  The payment.
     */
    public static function upTo(LedgerPayment $payment): Money
    {
        return $payment->awaitingDecision ? $payment->leftAsCredit : ShowPayment::leftToGiveBack($payment);
    }

    /**
     * The lines the payment paid that are a membership's dues.
     *
     * @param  list<LedgerPaidLine>  $paidLines  Every line the payment paid.
     * @return list<string> The ids of those lines, once each.
     */
    private static function duesLines(array $paidLines): array
    {
        $dues = [];
        foreach ($paidLines as $paid) {
            if ($paid->type === InvoiceLineType::MembershipTerm) {
                $dues[] = $paid->lineId;
            }
        }

        return array_values(array_unique($dues));
    }
}
