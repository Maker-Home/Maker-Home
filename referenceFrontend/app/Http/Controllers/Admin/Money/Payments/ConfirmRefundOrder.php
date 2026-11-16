<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/refundOrders/{refundOrderId}/confirmation`: confirm a refund ordered (docs/design.md
 * PAY-10, SEC-59, confirmRefundOrder), so the money goes back through the payment company that took the
 * payment. The API asks a recent reauthentication, whose dialog names the amount and the person, so the
 * first answer may draw it over the order's page, and its one answer sends the press again. A
 * confirmation never given moves nothing. Back on the order's page, which says where the refund stands.
 */
final readonly class ConfirmRefundOrder
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The order's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with its idempotency key.
     * @param  string  $refundOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $refundOrderId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.refundOrders.show', ['refundOrderId' => $refundOrderId]);
        $confirmed = $this->api->confirmRefundOrder($refundOrderId, MoneyForms::key($request));
        if ($confirmed instanceof Refusal) {
            return $this->outcome->refused($request, $confirmed, 'confirmRefundOrder', ShowRefundOrder::CONFIRM_FORM, $backTo, ['refundOrderId' => $refundOrderId]);
        }

        return $this->outcome->done($request, $backTo, 'The refund is confirmed. The payment company now gives the money back, and this page says when it has.');
    }
}
