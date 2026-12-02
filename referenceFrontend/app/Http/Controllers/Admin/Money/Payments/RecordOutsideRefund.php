<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\RecordOutsideRefundRequest;
use App\ApiClient\RecordOutsideRefundRequestAmount;
use App\ApiClient\RecordOutsideRefundRequestLines;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/payments/{paymentId}/outsideRefunds`: record money given back outside the system
 * (docs/design.md PAY-10, W-15 step 4, recordOutsideRefund), from its form, and go back to the payment.
 * The dispute it answers is sent only where one was chosen. An amount or a day that cannot be read is
 * marked on its field and nothing is sent. The API asks a recent reauthentication, so the dialog may be
 * drawn over the form's page.
 *
 * Opened from an item of the treasurer's queue for a refund of a canceled event that was not made, it
 * sends the amount as the item's lines alone ({@see RefundOfItem}), so it never comes off a live
 * registration's line of the same payment. Saved there, the browser goes back to the queue, as the
 * request's Referer from this frontend says ({@see RefererPage}), so the modal closes and the queue's items
 * are drawn again in place (public/assets/parts.js); from anywhere else it goes back to the payment's page,
 * where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}), so its way back
 * and its stepping stand.
 */
final readonly class RecordOutsideRefund
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the payment's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  MoneyForms  $forms  A field that cannot be sent.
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
     * @param  Request  $request  The form, with `amount`, `givenBackOn`, `reason`, `disputeId`, the
     *                            currency, the idempotency key and, from an item, its lines.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): RedirectResponse
    {
        $backTo = RefundOfItem::backTo($request, $this->urls, 'admin.payments.outsideRefund', $paymentId);
        if ($this->access->knownNotPermitted('recordOutsideRefund')) {
            return $this->outcome->notPermitted($request, ShowOutsideRefundForm::FORM, $backTo);
        }
        $currency = MoneyForms::currency($request);
        $amount = MoneyForms::amount($request, 'amount', $currency);
        $day = MoneyForms::day($request, 'givenBackOn');
        $fromItem = $amount === null ? [] : RefundOfItem::spread($request, $amount, $currency);
        $faults = array_filter([
            'amount' => $amount === null ? MoneyForms::amountFault($currency) : (is_string($fromItem) ? $fromItem : null),
            'givenBackOn' => $day === null ? 'Enter the day the money was refunded.' : null,
        ]);
        if ($amount === null || $day === null || is_string($fromItem)) {
            return $this->forms->notSent($request, ShowOutsideRefundForm::FORM, $backTo, $faults);
        }
        $dispute = FormInput::filled($request, 'disputeId');
        $recorded = $this->api->recordOutsideRefund($paymentId, new RecordOutsideRefundRequest(
            new RecordOutsideRefundRequestAmount($amount, $currency),
            $day,
            FormInput::text($request, 'reason'),
            $dispute ?? Omitted::Field,
            $fromItem === [] ? Omitted::Field : array_map(static fn (array $line): RecordOutsideRefundRequestLines => new RecordOutsideRefundRequestLines($line['lineId'], $line['amount']), $fromItem),
        ), MoneyForms::key($request));
        if ($recorded instanceof Refusal) {
            return $this->outcome->refused($request, $recorded, 'recordOutsideRefund', ShowOutsideRefundForm::FORM, $backTo, ['paymentId' => $paymentId]);
        }

        // Back to the queue, or to the payment's page as it was opened, its way back and its stepping kept.
        $page = $this->urls->route('admin.payments.show', ['paymentId' => $paymentId, ...OpenedFrom::keptOrSent($request)]);

        return $this->outcome->done($request, RefererPage::at($request, RefundOfItem::queue($this->urls)) ?? $page, 'The refund made outside the system is recorded.');
    }
}
