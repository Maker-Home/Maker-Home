{{--
    One invoice (App\Http\Controllers\Admin\Money\Invoices\ShowInvoice, PAY-5, PAY-13, PAY-19, ADM-1, W-15), a
    record's page with no field of its own, under its head (<x-record-head>, the part #invoiceHead), which
    stays in view: the way back and stepping ($steps), the invoice by its reference, and in the head's line
    where it stands, in its tone, with Overdue beside it where it is; under it, in small type, the amount due
    once the payer's credit comes off (the read's amountDue), or "Paid in full" where nothing is due ("Nothing
    due" on a void invoice), the due day, and the payer, a link to their page where the caller may open it. It has no Save and one section, so no
    tabs. Its acts stand at the right: Print, drawn hidden and shown by public/assets/invoice.js, which
    prints the invoice document alone; and while it is owed here ($owes), its one main act stands where Save
    would: Record a payment made outside, which opens its form in a modal; and More holds Charge the saved
    card, an "are you sure" box that names what the card is charged once the payer's credit comes off, the
    read's amountDue, with the credit spent first where some is, and the payer, and carries $chargeKey, the
    invoice's tag and that amount back as the server's expectedTotal; where the credit pays it all, the box
    is Pay with their credit. Its refusal stands inside its box, which opens again where it comes back
    refused. Each is drawn disabled for a person who may not make the call it makes.

    Under the head, in the part #invoiceActs, which is not printed: a refusal of the charge as a notice
    wherever its box is not drawn, the invoice no longer owed or the person not allowed to charge it
    ($chargeRefusedAsNotice); for an invoice that passed to someone other than the person it was raised for
    ($invoice->reassigned), who it was raised for (the legal name it keeps, or "another person" where the
    answer does not give it) and who owes it now, or paid it, with a link to that person; and the line that
    says the invoice was imported. Then the part #invoiceFacts holds the page's one section, the invoice
    document (<x-feature::billing.invoice-document>), whose heading is the section's, with each line's Adjust in a last
    column that is not printed (admin.money.invoices.lineActions, drawn disabled where the person may not
    adjust it), opening its form in a modal, and each payment received leading to its page. Beside it, the
    card Details, which is not printed, says what the document does not: the invoice's Type, where it came
    from, and when it was Raised, by billing, by the person who raised it by hand, or by the key that asked.

    Every press acts in place (public/assets/parts.js) and names every part, the part it is made in first:
    Record a payment by ShowInvoice::HEAD, Charge the saved card by ShowInvoice::CHARGE, Adjust by
    ShowInvoice::DETAILS. Charge the saved card leads on to the charge's own page, which goes back to the
    invoice; a press the API asks a reauthentication of loads the page with the dialog that confirms it is
    you, as before.
--}}
@use('App\Http\Controllers\Admin\Money\Invoices\ShowInvoice')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $title = 'Invoice '.$invoice->reference;
    $stillDue = $invoice->amountDue ?? $invoice->owed;
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <link rel="stylesheet" href="/assets/invoice.css?v={{ (int) filemtime(public_path('assets/invoice.css')) }}">
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/invoice.js?v={{ (int) filemtime(public_path('assets/invoice.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="invoiceHead" :tone="MoneyWords::invoiceTone($invoice->state, $invoice->overdue)">
        <x-slot:line>
            <x-status :tone="MoneyWords::invoiceTone($invoice->state)" data-testid="invoiceState">{{ MoneyWords::invoiceState($invoice->state) }}</x-status>
            @if ($invoice->overdue)
                <x-status tone="danger" data-testid="overdue">Overdue</x-status>
            @endif
        </x-slot:line>
        <x-slot:facts>
            <span data-testid="invoiceAmountDue">{{ MoneyWords::isNothing($stillDue) ? ($invoice->state === \App\ApiClient\LedgerInvoiceState::Void ? 'Nothing due' : 'Paid in full') : MoneyWords::money($stillDue).' due' }}</span>
            <span data-testid="invoiceDueOn">Due {{ \App\Support\Admin\MembershipWords::day($invoice->dueOn) }}</span>
            <span data-testid="invoicePayer"><x-person-link :person="$invoice->payer" data-testid="payer" /></span>
        </x-slot:facts>
        @if ($owes)
            @php
                // What the card is charged and what credit pays first, as the server's read says (PAY-32).
                $due = $invoice->amountDue ?? $invoice->owed;
                $credit = $invoice->creditApplied;
                $byCredit = $credit !== null && $credit->amount > 0 && $due->amount === 0;
            @endphp
            <x-slot:actions>
                <x-permitted-action item operation="payInvoiceWithSavedMethod" :relationships="$relationships" :label="$byCredit ? 'Pay with their credit' : 'Charge the saved card'" testid="chargeForm">
                    <x-confirm-action item id="chargeInvoice" testid="chargeForm" :label="$byCredit ? 'Pay with their credit' : 'Charge the saved card'" tone="primary"
                                      :title="$byCredit ? 'Pay this invoice with '.$invoice->payer->name.'\'s credit?' : 'Charge '.MoneyWords::money($due).' to '.$invoice->payer->name.'\'s saved card?'" :confirm="$byCredit ? 'Pay with their credit' : 'Charge '.MoneyWords::money($due)"
                                      :action="route('admin.invoices.charge', ['invoiceId' => $invoice->id, ...$kept])" :opens="$faults->form === ShowInvoice::CHARGE_FORM"
                                      :target="\App\Http\Controllers\Admin\Money\Invoices\ShowInvoice::CHARGE"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowInvoice::CHARGE_FORM, $invoice->etag)">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $chargeKey }}">
                            @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                            @if ($invoice->amountDue !== null)
                                <input type="hidden" name="{{ \App\Http\Controllers\Admin\Money\Invoices\ChargeInvoice::SHOWN }}" value="{{ \App\Support\Payments\AmountShown::field($invoice->amountDue) }}">
                            @endif
                        </x-slot:fields>
                        @include('admin.shared.formRefusal', ['form' => ShowInvoice::CHARGE_FORM])
                        @if ($credit !== null && $credit->amount > 0)
                            <p data-testid="chargeCredit">{{ MoneyWords::money($credit) }} of {{ $invoice->payer->name }}'s credit is spent on it first.</p>
                        @endif
                        @if (! $byCredit)
                            <p class="text-secondary">The payment company charges the card {{ $invoice->payer->name }} saved for renewals, for what this invoice still owes. You may be asked to confirm it is you.</p>
                        @endif
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
        <x-slot:act>
            <x-button small type="button" data-mh-invoice-print hidden testid="invoicePrint">Print</x-button>
            @if ($owes)
                <x-button small variant="primary" :href="route('admin.invoices.payment', ['invoiceId' => $invoice->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Invoices\ShowInvoice::HEAD" testid="recordPayment" operation="recordExternalPayment">Record a payment</x-button>
            @endif
        </x-slot:act>
    </x-record-head>

    <div class="mh-record">
        <div id="invoiceActs" class="mh-invoice-screen" data-mh-part>
            @if ($chargeRefusedAsNotice)
                @include('admin.shared.formRefusal', ['form' => ShowInvoice::CHARGE_FORM, 'asNotice' => true])
            @endif
            @if ($invoice->reassigned)
                <p class="text-secondary" data-testid="invoiceReassigned">Raised for {{ $invoice->raisedFor?->legalName ?? 'another person' }}. {{ $invoice->owed->amount > 0 ? 'Now owed by' : 'Paid by' }} <x-person-link :person="$invoice->payer" plain />.</p>
            @endif
            @if ($invoice->broughtByImport)
                <x-alert tone="info" data-testid="imported">This invoice was imported. While the system it came from still bills it, it takes no payment here.</x-alert>
            @endif
        </div>
        <div id="invoiceFacts" data-mh-part>
            <x-record-section id="invoiceSummary" title="Invoice" testid="sectionInvoice">
                <x-feature::billing.invoice-document :invoice="$invoice" actions="admin.money.invoices.lineActions" :with="['invoice' => $invoice, 'kept' => $kept]" payment-links />
                <x-slot:side>
                    <x-card title="Details" id="invoiceDetailsTitle" class="mh-invoice-screen" testid="invoiceDetails" :level="3">
                        <dl class="mb-0">
                            <dt>Type</dt><dd data-testid="invoiceType">{{ MoneyWords::invoiceType($invoice->type) }}</dd>
                            <dt>Raised</dt>
                            <dd class="mb-0" data-testid="invoiceRaised"><x-moment :at="$invoice->raisedAt" /> · @if ($invoice->raisedByIntegrationKey !== null)by {{ $invoice->raisedByIntegrationKey->name }}@elseif ($invoice->raisedByPersonId !== null)<a href="{{ route('admin.people.show', ['personId' => $invoice->raisedByPersonId]) }}">by hand</a>@else by billing @endif</dd>
                        </dl>
                    </x-card>
                </x-slot:side>
            </x-record-section>
        </div>
    </div>
</x-layouts.admin>
