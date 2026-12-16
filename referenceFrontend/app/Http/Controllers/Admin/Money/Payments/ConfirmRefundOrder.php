<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/refund-orders/{refundOrderId}/confirmation`: confirm a refund ordered (docs/design.md
 * PAY-10, SEC-59, confirmRefundOrder), so the money goes back through the payment company that took the
 * payment. The API asks a recent reauthentication, whose dialog names the amount and the person, so the
 * first answer may draw it over the order's page, and its one answer sends the press again. A
 * confirmation never given moves nothing. Back on the order's page, which says where the refund stands;
 * pressed on the order's page opened from the treasurer's list, as the request's Referer says, back on
 * the list, whose items are drawn again ({@see RefundOfItem::backToTaskList()}). A refusal is drawn on the
 * order's page as it was opened.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ConfirmRefundOrder
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The order's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with its idempotency key.
     * @param  string  $refundOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $refundOrderId): RedirectResponse
    {
        $fromTaskList = RefundOfItem::backToTaskList($request, $this->urls, $refundOrderId);
        // Back to the page as it was opened, its way back and its stepping kept.
        $backTo = $this->urls->route('admin.refundOrders.show', ['refundOrderId' => $refundOrderId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('confirmRefundOrder')) {
            return $this->outcome->notPermitted($request, ShowRefundOrder::CONFIRM_FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'confirmRefundOrder', ShowRefundOrder::CONFIRM_FORM, $backTo);
        }
        $confirmed = $this->api->confirmRefundOrder($refundOrderId, MoneyForms::key($request), $etag);
        if ($confirmed instanceof Refusal) {
            return $this->outcome->refused($request, $confirmed, 'confirmRefundOrder', ShowRefundOrder::CONFIRM_FORM, $backTo, ['refundOrderId' => $refundOrderId]);
        }

        if ($fromTaskList) {
            return $this->outcome->done($request, RefundOfItem::taskList($this->urls), 'Refund confirmed');
        }

        return $this->outcome->done($request, $backTo, 'Refund confirmed');
    }
}
