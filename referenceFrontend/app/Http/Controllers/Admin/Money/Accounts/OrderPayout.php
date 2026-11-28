<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiClient;
use App\ApiClient\LedgerOutsideMethod;
use App\ApiClient\Omitted;
use App\ApiClient\OrderCreditPayoutRequest;
use App\ApiClient\OrderCreditPayoutRequestAmount;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/creditPayouts`: order a payout of a person's credit from its form
 * (docs/design.md PAY-41, orderCreditPayout), and go on to the order's page, which names the amount and
 * the person and asks for the confirmation. Nothing is spent here. A method not chosen or an amount that
 * cannot be read is marked and nothing is sent; a refusal, as for more than they have in credit, goes
 * back to the form in the API's words.
 * A person who may not pay credit out, whose Pay out credit is drawn disabled, is refused here before
 * anything is sent, where the form is posted anyway. Ordered, it goes on to the order's page, which steps
 * through the person's orders on the account it was made on ({@see OpenedFrom::on()}).
 */
final readonly class OrderPayout
{
    /** What the order's page says once it is ordered. */
    public const string ORDERED = 'The payout is ordered. Nothing is spent until you confirm it in More.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the order's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `amount`, `method`, `note`, the currency and the idempotency key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.accounts.payout', ['personId' => $personId]);
        if ($this->access->knownNotPermitted('orderCreditPayout')) {
            return $this->outcome->notPermitted($request, ShowOrderPayout::FORM, $backTo);
        }
        $currency = MoneyForms::currency($request);
        $method = LedgerOutsideMethod::tryFrom(FormInput::text($request, 'method'));
        $amount = MoneyForms::amount($request, 'amount', $currency);
        $faults = array_filter([
            'method' => $method === null ? 'Choose how it is paid out.' : null,
            'amount' => $amount === null ? MoneyForms::amountFault($currency) : null,
        ]);
        if ($method === null || $amount === null) {
            return $this->forms->notSent($request, ShowOrderPayout::FORM, $backTo, $faults);
        }
        $ordered = $this->api->orderCreditPayout($personId, new OrderCreditPayoutRequest(
            new OrderCreditPayoutRequestAmount($amount, $currency),
            $method,
            FormInput::filled($request, 'note') ?? Omitted::Field,
        ), MoneyForms::key($request));
        if ($ordered instanceof Refusal) {
            return $this->outcome->refused($request, $ordered, 'orderCreditPayout', ShowOrderPayout::FORM, $backTo);
        }

        // The order's page steps through the person's orders on the account it was made on, as that page was opened.
        $order = OpenedFrom::on($request, $this->urls->route('admin.creditPayouts.show', ['creditPayoutOrderId' => $ordered->id]), $this->urls->route('admin.accounts.show', ['personId' => $personId], false));

        return $this->outcome->done($request, $order, self::ORDERED);
    }
}
