<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\LedgerOutsideMethod;
use App\ApiClient\Omitted;
use App\ApiClient\RecordOutsidePaymentRequest;
use App\ApiClient\RecordOutsidePaymentRequestAmount;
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
 * `POST /admin/invoices/{invoiceId}/outsidePayments`: record a payment made outside the system from its
 * form (docs/design.md PAY-12, W-15 step 1, recordOutsidePayment), and go back to the invoice. The note
 * is sent only where one was typed. A method not chosen, an amount or a day that cannot be read is marked
 * and nothing is sent. The API asks a recent reauthentication, so the dialog may be drawn over the form's
 * page.
 * A person who may not record a payment, whose Record a payment is drawn disabled, is refused here before
 * anything is sent, where the form is posted anyway. Saved, it goes back to the invoice's page, where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}),
 * so its way back and stepping stay.
 */
final readonly class RecordOutsidePayment
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the invoice's page.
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
     * @param  Request  $request  The form, with `method`, `amount`, `receivedOn`, `note`, the currency and the idempotency key.
     * @param  string  $invoiceId  The invoice's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.invoices.payment', ['invoiceId' => $invoiceId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('recordOutsidePayment')) {
            return $this->outcome->notPermitted($request, ShowRecordPayment::FORM, $backTo);
        }
        $currency = MoneyForms::currency($request);
        $method = LedgerOutsideMethod::tryFrom(FormInput::text($request, 'method'));
        $amount = MoneyForms::amount($request, 'amount', $currency);
        $day = MoneyForms::day($request, 'receivedOn');
        $faults = array_filter([
            'method' => $method === null ? 'Choose how it was paid.' : null,
            'amount' => $amount === null ? MoneyForms::amountFault($currency) : null,
            'receivedOn' => $day === null ? 'Enter the day it was received.' : null,
        ]);
        if ($method === null || $amount === null || $day === null) {
            return $this->forms->notSent($request, ShowRecordPayment::FORM, $backTo, $faults);
        }
        $recorded = $this->api->recordOutsidePayment($invoiceId, new RecordOutsidePaymentRequest(
            $method,
            new RecordOutsidePaymentRequestAmount($amount, $currency),
            $day,
            FormInput::filled($request, 'note') ?? Omitted::Field,
        ), MoneyForms::key($request));
        if ($recorded instanceof Refusal) {
            return $this->outcome->refused($request, $recorded, 'recordOutsidePayment', ShowRecordPayment::FORM, $backTo, ['invoiceId' => $invoiceId]);
        }

        $page = $this->urls->route('admin.invoices.show', ['invoiceId' => $invoiceId, ...OpenedFrom::keptOrSent($request)]);

        return $this->outcome->done($request, $page,
            'Payment '.$recorded->reference.' is recorded. '.$recorded->payer->name.' is told of it.');
    }
}
