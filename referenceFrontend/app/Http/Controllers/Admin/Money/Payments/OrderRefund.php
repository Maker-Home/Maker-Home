<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\OrderRefundRequest;
use App\ApiClient\OrderRefundRequestAmount;
use App\ApiClient\OrderRefundRequestLines;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/payments/{paymentId}/refundOrders`: order a refund from its form (docs/design.md PAY-10,
 * W-15 step 2, orderRefund), and go on to the order's page, which names the amount and the person and
 * asks for the confirmation. Nothing moves here. What goes back of each line is sent only where the
 * admin typed it, and the paid-through day is sent as moving back only for a yes. An amount that cannot
 * be read is marked on its field and nothing is sent; a refusal goes back to the form in the API's
 * words, with what was typed put back. A form opened from an item of the treasurer's queue sends the
 * amount as the item's lines alone ({@see RefundOfItem}), and goes back to the form from the item. Sent
 * from the queue, as the request's Referer says, it goes on to the order's page marked as from the queue,
 * so that page goes back to the queue ({@see RefundOfItem::orderPage()}).
 */
final readonly class OrderRefund
{
    /** The field that holds what goes back of each line, by the line's id. */
    public const string LINES = 'lines';

    /** The field that answers whether the paid-through day moves back: `yes`, or anything else for no. */
    public const string MOVES_BACK = 'movesPaidThroughBack';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the order's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  MoneyForms  $forms  An amount that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private MoneyForms $forms,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `amount`, `reason`, `lines` by line id, `movesPaidThroughBack`,
     *                            the currency it is typed in and its idempotency key.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): RedirectResponse
    {
        $backTo = RefundOfItem::backTo($request, $this->urls, 'admin.payments.refund', $paymentId);
        if ($this->access->knownNotPermitted('orderRefund')) {
            return $this->outcome->notPermitted($request, ShowRefundForm::FORM, $backTo);
        }
        $currency = MoneyForms::currency($request);
        $faults = [];
        $amount = MoneyForms::amount($request, 'amount', $currency);
        if ($amount === null) {
            $faults['amount'] = MoneyForms::amountFault($currency);
        }
        $lines = [];
        foreach (FormInput::named($request, self::LINES) as $lineId => $typed) {
            if (trim($typed) === '') {
                continue;
            }
            $lineAmount = MoneyAmount::minorUnits($typed, $currency);
            if ($lineAmount === null || $lineAmount <= 0) {
                $faults[self::LINES.'.'.$lineId] = MoneyForms::amountFault($currency);

                continue;
            }
            $lines[] = new OrderRefundRequestLines($lineId, $lineAmount);
        }
        $fromItem = $amount === null ? [] : RefundOfItem::spread($request, $amount, $currency);
        if (is_string($fromItem)) {
            $faults['amount'] = $fromItem;
        } elseif ($fromItem !== []) {
            $lines = array_map(static fn (array $line): OrderRefundRequestLines => new OrderRefundRequestLines($line['lineId'], $line['amount']), $fromItem);
        }
        if ($faults !== [] || $amount === null) {
            return $this->forms->notSent($request, ShowRefundForm::FORM, $backTo, $faults);
        }
        $ordered = $this->api->orderRefund($paymentId, new OrderRefundRequest(
            new OrderRefundRequestAmount($amount, $currency),
            FormInput::text($request, 'reason'),
            $lines === [] ? Omitted::Field : $lines,
            FormInput::text($request, self::MOVES_BACK) === 'yes' ? true : Omitted::Field,
        ), MoneyForms::key($request));
        if ($ordered instanceof Refusal) {
            return $this->outcome->refused($request, $ordered, 'orderRefund', ShowRefundForm::FORM, $backTo);
        }

        return $this->outcome->done($request, RefundOfItem::orderPage($request, $this->urls, $ordered->id, $paymentId),
            'The refund is ordered. Nothing is refunded until you confirm it in More.');
    }
}
