<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\RaiseInvoiceRequest;
use App\ApiClient\RaiseInvoiceRequestLines;
use App\ApiClient\RaiseInvoiceRequestLinesAmount;
use App\ApiClient\RaiseInvoiceRequestLinesType;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/invoices`: raise an invoice by hand from its form (docs/design.md PAY-19,
 * D268, raiseInvoice), and go on to the invoice's page, where it can be charged to the saved card. A line
 * left empty is not sent; a line with words and no amount, or an amount that cannot be read, is marked and
 * nothing is sent, as is a form with no line. The due day is sent only where one was typed, and blocking
 * registrations only where it was ticked. The API asks a recent reauthentication, so the dialog may be
 * drawn over the form's page; a role that may not raise this invoice is refused in the API's words. A
 * press of "+ Add line" or a line's Remove sent with script off saves nothing and draws the form again with
 * one line more or one line less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class RaiseInvoice
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the invoice's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `lines` (each its `type`, `words` and `amount`), `reason`,
     *                            `dueOn`, the currency and the idempotency key.
     * @param  string  $personId  The person who pays it, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.invoices.create', ['personId' => $personId]);
        $rows = $this->outcome->rowsChanged($request, ShowRaiseInvoice::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $currency = MoneyForms::currency($request);
        $faults = [];
        $lines = [];
        $sent = FormInput::group($request, 'lines');
        foreach ($sent as $place => $row) {
            $row = is_array($row) ? $row : [];
            $cell = static fn (string $name): string => is_string($row[$name] ?? null) ? trim($row[$name]) : '';
            $words = $cell('words');
            $typed = $cell('amount');
            if ($words === '' && $typed === '') {
                continue;
            }
            $amount = MoneyAmount::minorUnits($typed, $currency);
            if ($amount === null || $amount <= 0) {
                $faults['lines.'.$place.'.amount'] = MoneyForms::amountFault($currency);

                continue;
            }
            if ($words === '') {
                $faults['lines.'.$place.'.words'] = 'Say what the line is for.';

                continue;
            }
            $type = RaiseInvoiceRequestLinesType::tryFrom($cell('type')) ?? RaiseInvoiceRequestLinesType::Fee;
            $lines[] = new RaiseInvoiceRequestLines($type, $words, new RaiseInvoiceRequestLinesAmount($amount, $currency));
        }
        if ($lines === [] && $faults === []) {
            $faults['lines.'.(array_key_first($sent) ?? 0).'.words'] = 'Enter at least one line.';
        }
        $dueOn = FormInput::filled($request, 'dueOn');
        $day = MoneyForms::day($request, 'dueOn');
        if ($dueOn !== null && $day === null) {
            $faults['dueOn'] = 'Enter a day, or leave it empty for today.';
        }
        if ($faults !== []) {
            return $this->forms->notSent($request, ShowRaiseInvoice::FORM, $backTo, $faults);
        }
        $raised = $this->api->raiseInvoice(new RaiseInvoiceRequest(
            $personId,
            $lines,
            FormInput::text($request, 'reason'),
            $day ?? Omitted::Field,
        ), MoneyForms::key($request));
        if ($raised instanceof Refusal) {
            return $this->outcome->refused($request, $raised, 'raiseInvoice', ShowRaiseInvoice::FORM, $backTo, []);
        }

        return $this->outcome->done($request, $this->urls->route('admin.invoices.show', ['invoiceId' => $raised->id]),
            'Invoice '.$raised->reference.' is created, and '.$raised->payer->name.' is told of it.');
    }
}
