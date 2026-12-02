<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\PaymentReportsRefundHandSettlement;
use App\ApiClient\Refusal;
use App\ApiClient\SettleRefundByHandRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/refundOrders/{refundOrderId}/handSettlement`: settle a stuck refund by hand (docs/design.md
 * PAY-10, settleRefundByHand), from its form. Given back sends the company's id for the refund and the
 * day; not given back sends neither, whatever was typed. A choice not made, or a day that is not one,
 * is marked and nothing is sent. The API asks a recent reauthentication, so the dialog may be drawn
 * over the form's page. Back on the order's page, where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}),
 * so its way back and its stepping stand.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SettleRefund
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the order's page.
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
     * @param  Request  $request  The form, with `outcome`, `companyReference` and `givenBackOn`.
     * @param  string  $refundOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $refundOrderId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.refundOrders.settle', ['refundOrderId' => $refundOrderId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('settleRefundByHand')) {
            return $this->outcome->notPermitted($request, ShowSettleRefund::FORM, $backTo);
        }
        $outcome = PaymentReportsRefundHandSettlement::tryFrom(FormInput::text($request, 'outcome'));
        if ($outcome === null) {
            return $this->forms->notSent($request, ShowSettleRefund::FORM, $backTo, ['outcome' => 'Choose what the payment company\'s records show.']);
        }
        $givenBack = $outcome === PaymentReportsRefundHandSettlement::GivenBack;
        $day = MoneyForms::day($request, 'givenBackOn');
        if ($givenBack && $day === null) {
            return $this->forms->notSent($request, ShowSettleRefund::FORM, $backTo, ['givenBackOn' => 'Enter the day the money was refunded.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'settleRefundByHand', ShowSettleRefund::FORM, $backTo);
        }
        $settled = $this->api->settleRefundByHand($refundOrderId, new SettleRefundByHandRequest(
            $outcome,
            $givenBack ? FormInput::text($request, 'companyReference') : Omitted::Field,
            $givenBack ? $day : Omitted::Field,
        ), MoneyForms::key($request), $etag);
        if ($settled instanceof Refusal) {
            return $this->outcome->refused($request, $settled, 'settleRefundByHand', ShowSettleRefund::FORM, $backTo, ['refundOrderId' => $refundOrderId]);
        }

        $page = $this->urls->route('admin.refundOrders.show', ['refundOrderId' => $refundOrderId, ...OpenedFrom::keptOrSent($request)]);

        return $this->outcome->done($request, $page,
            $givenBack ? 'The refund is recorded as completed.' : 'The refund is recorded as not completed. That part of the payment can be refunded again.');
    }
}
