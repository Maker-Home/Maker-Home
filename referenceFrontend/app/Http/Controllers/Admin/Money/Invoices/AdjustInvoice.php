<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateInvoiceAdjustmentRequest;
use App\ApiClient\CreateInvoiceAdjustmentRequestAmount;
use App\ApiClient\LedgerAdjustmentType;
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
 * `POST /admin/invoices/{invoiceId}/lines/{lineId}/adjustments`: correct one line of an invoice from its
 * form (docs/design.md PAY-5, W-15 step 3, createInvoiceAdjustment), and go back to the invoice. A choice not made,
 * or an amount that cannot be read, is marked and nothing is sent. The API asks a recent
 * reauthentication, so the dialog may be drawn over the form's page; a refusal, as for more than is owed
 * or a refund of the line still under way, goes back to the form in the API's words.
 * A person who may not adjust an invoice, whose Adjust is drawn disabled, is refused here before anything
 * is sent, where the form is posted anyway. Saved, it goes back to the invoice's page, where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}),
 * so its way back and stepping stay.
 */
final readonly class AdjustInvoice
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
     * @param  Request  $request  The form, with `type`, `amount`, `reason`, the currency and the idempotency key.
     * @param  string  $invoiceId  The invoice's id, from the path.
     * @param  string  $lineId  The line's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId, string $lineId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.invoices.adjust', ['invoiceId' => $invoiceId, 'lineId' => $lineId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('createInvoiceAdjustment')) {
            return $this->outcome->notPermitted($request, ShowAdjustInvoice::FORM, $backTo);
        }
        $currency = MoneyForms::currency($request);
        $type = LedgerAdjustmentType::tryFrom(FormInput::text($request, 'type'));
        $amount = MoneyForms::amount($request, 'amount', $currency);
        $faults = array_filter([
            'type' => $type === null ? 'Choose whether the amount is waived or voided.' : null,
            'amount' => $amount === null ? MoneyForms::amountFault($currency) : null,
        ]);
        if ($type === null || $amount === null) {
            return $this->forms->notSent($request, ShowAdjustInvoice::FORM, $backTo, $faults);
        }
        $adjusted = $this->api->createInvoiceAdjustment($invoiceId, new CreateInvoiceAdjustmentRequest($type, $lineId, new CreateInvoiceAdjustmentRequestAmount($amount, $currency), FormInput::text($request, 'reason')), MoneyForms::key($request));
        if ($adjusted instanceof Refusal) {
            return $this->outcome->refused($request, $adjusted, 'createInvoiceAdjustment', ShowAdjustInvoice::FORM, $backTo, ['invoiceId' => $invoiceId]);
        }

        $page = $this->urls->route('admin.invoices.show', ['invoiceId' => $invoiceId, ...OpenedFrom::keptOrSent($request)]);

        return $this->outcome->done($request, $page,
            $type === LedgerAdjustmentType::Waive ? 'The amount is waived.' : 'The amount is voided.');
    }
}
