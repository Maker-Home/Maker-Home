{{--
    One invoice (App\Http\Controllers\Admin\Money\Invoices\ShowInvoice, PAY-5, PAY-19, ADM-1, W-15), a record's
    page with no field of its own, under its head (<x-record-head>, the part #invoiceHead), which stays in view:
    the way back and stepping ($steps), the invoice by its reference, and in the head's line where it stands,
    in its tone, with Overdue beside it where it is. It has no Save. While it is owed here ($owes), its one
    main act stands where Save would: Record a payment made outside, which opens its form in a modal; and More
    holds Charge the saved card, an "are you sure" box that names what the card is charged once the payer's
    credit comes off, the read's amountDue, with the credit spent first where some is, and the payer, and
    carries $chargeKey, the invoice's tag and that amount back as the server's expectedTotal; where the credit
    pays it all, the box is Pay with their credit. Its refusal stands inside its box, which opens again where
    it comes back refused. Each is drawn disabled for a person who may not make the call it makes.

    Under the head, in the part #invoiceActs: a refusal of the charge as a notice wherever its box is not
    drawn, the invoice no longer owed or the person not allowed to charge it ($chargeRefusedAsNotice); for an invoice that passed to someone other than the person it was
    raised for ($invoice->reassigned), who it was raised for (the legal name it keeps, or "another person"
    where the answer does not give it) and who owes it now, or paid it, with a link to that person; and the
    line that says the invoice was imported. Then the part #invoiceFacts holds the page's two sections, which
    the head links to. Invoice: the summary, with Billed to and the legal name the invoice keeps where the
    answer gives it (MEM-13), beside the lines, each with its price, its taxes, what voids and amounts waived
    took off it, what was paid and given back of it and what is owed, each line's corrections under it, and
    Adjust (drawn disabled where the person may not adjust it) opening its form in a modal. Payments: the
    payments that paid it, each leading to its page.

    Every press acts in place (public/assets/parts.js) and names every part, the part it is made in first:
    Record a payment by ShowInvoice::HEAD, Charge the saved card by ShowInvoice::CHARGE, Adjust by
    ShowInvoice::FACTS. Charge the saved card leads on to the charge's own page, which goes back to the
    invoice; a press the API asks a reauthentication of loads the page with the dialog that confirms it is
    you, as before.
--}}
@use('App\Http\Controllers\Admin\Money\Invoices\ShowInvoice')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $title = 'Invoice '.$invoice->reference;
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="invoiceHead" :tone="MoneyWords::invoiceTone($invoice->state, $invoice->overdue)"
                   :sections="['invoiceSummary' => 'Invoice', 'invoicePayments' => 'Payments']">
        <x-slot:line>
            <x-status :tone="MoneyWords::invoiceTone($invoice->state)" data-testid="invoiceState">{{ MoneyWords::invoiceState($invoice->state) }}</x-status>
            @if ($invoice->overdue)
                <x-status tone="danger" data-testid="overdue">Overdue</x-status>
            @endif
        </x-slot:line>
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
            <x-slot:act>
                <x-button small variant="primary" :href="route('admin.invoices.payment', ['invoiceId' => $invoice->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Invoices\ShowInvoice::HEAD" testid="recordPayment" operation="recordOutsidePayment">Record a payment</x-button>
            </x-slot:act>
        @endif
    </x-record-head>

    <div class="mh-record">
        <div id="invoiceActs" data-mh-part>
            @if ($chargeRefusedAsNotice)
                @include('admin.shared.formRefusal', ['form' => ShowInvoice::CHARGE_FORM, 'asNotice' => true])
            @endif
            @if ($invoice->reassigned)
                <p class="text-secondary" data-testid="invoiceReassigned">Raised for {{ $invoice->raisedFor?->legalName ?? 'another person' }}. {{ $invoice->owed->amount > 0 ? 'Now owed by' : 'Paid by' }} <x-person-link :id="$invoice->payer->id" :name="$invoice->payer->name" />.</p>
            @endif
            @if ($invoice->broughtByImport)
                <x-alert tone="info" data-testid="imported">This invoice was imported. While the system it came from still bills it, it takes no payment here.</x-alert>
            @endif
        </div>
        <div id="invoiceFacts" data-mh-part>
            <x-record-section id="invoiceSummary" title="Invoice" testid="sectionInvoice">
                <x-slot:side>
                    <x-card title="Summary" id="summaryTitle" testid="summary" :level="3">
                        <dl class="mb-0">
                            <dt>Paid by</dt><dd><x-person-link :id="$invoice->payer->id" :name="$invoice->payer->name" data-testid="payer" /></dd>
                            @if ($invoice->raisedFor !== null)
                                <dt>Billed to</dt><dd data-testid="billedTo">{{ $invoice->raisedFor->legalName }}</dd>
                            @endif
                            <dt>Type</dt><dd>{{ MoneyWords::invoiceType($invoice->type) }}</dd>
                            @if ($invoice->reason !== null)
                                <dt>Reason</dt><dd data-testid="reason">{{ $invoice->reason }}</dd>
                            @endif
                            <dt>Created</dt><dd><x-moment :at="$invoice->raisedAt" /></dd>
                            <dt>Due</dt><dd>{{ MembershipWords::day($invoice->dueOn) }}</dd>
                            <dt>Total</dt><dd data-testid="total">{{ MoneyWords::money($invoice->total) }}</dd>
                            <dt>Of which tax</dt><dd>{{ MoneyWords::money($invoice->tax) }}</dd>
                            <dt>Paid</dt><dd data-testid="paid">{{ MoneyWords::money($invoice->paid) }}</dd>
                            <dt>Owed</dt><dd class="mb-0" data-testid="owed">{{ MoneyWords::money($invoice->owed) }}</dd>
                        </dl>
                    </x-card>
                </x-slot:side>
                <x-card title="Lines" id="linesTitle" flush testid="lines" :level="3">
                    <x-table label="Lines" :headings="['Line', 'Price', 'Tax', 'Discount', 'Paid', 'Refunded', 'Owed', 'Status']" :actions="true">
                        @foreach ($invoice->lines as $line)
                            <tr data-testid="line">
                                <td>
                                    {{ $line->words }}
                                    <div class="text-secondary small">{{ MoneyWords::lineType($line->type) }}@if ($line->termStartsOn !== null), {{ MembershipWords::day($line->termStartsOn) }} to {{ MembershipWords::day($line->termEndsOn) }}@endif</div>
                                    @foreach ($line->adjustments as $adjustment)
                                        <div class="small" data-testid="adjustment">{{ MoneyWords::adjustmentType($adjustment->type) }} {{ MoneyWords::money($adjustment->amount) }}, <x-moment :at="$adjustment->createdAt" />: {{ $adjustment->reason }}</div>
                                    @endforeach
                                </td>
                                <td data-testid="lineAmount">{{ MoneyWords::money($line->amount) }}</td>
                                <td>
                                    @forelse ($line->taxes as $tax)
                                        <div>{{ $tax->name }} {{ MoneyWords::money($tax->amount) }}</div>
                                    @empty
                                        None
                                    @endforelse
                                </td>
                                <td>{{ MoneyWords::money($line->adjusted) }}</td>
                                <td>{{ MoneyWords::money($line->paid) }}</td>
                                <td>{{ MoneyWords::money($line->refunded) }}</td>
                                <td data-testid="lineOwed">{{ MoneyWords::money($line->owed) }}</td>
                                <td>{{ MoneyWords::lineState($line->state) }}</td>
                                <td>
                                    <x-permitted-action operation="createInvoiceAdjustment" label="Adjust" testid="adjustLine" small>
                                        <x-button small :href="route('admin.invoices.adjust', ['invoiceId' => $invoice->id, 'lineId' => $line->id, ...$kept])" :of="$line->words" modal :target="\App\Http\Controllers\Admin\Money\Invoices\ShowInvoice::FACTS" testid="adjustLine">Adjust</x-button>
                                    </x-permitted-action>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                </x-card>
            </x-record-section>
            <x-record-section id="invoicePayments" title="Payments" testid="sectionPayments">
                <x-card title="Payments" id="paymentsTitle" flush testid="invoicePayments" :level="3">
                    @if ($invoice->payments === [])
                        <x-empty testid="unpaid">Nothing has paid this invoice yet.</x-empty>
                    @else
                        <x-table label="Payments of this invoice" :headings="['Payment', 'Method', 'Received', 'Paid of this invoice']">
                            @foreach ($invoice->payments as $paid)
                                <tr data-testid="invoicePayment">
                                    <td><a href="{{ route('admin.payments.show', ['paymentId' => $paid->paymentId]) }}">{{ $paid->reference }}</a></td>
                                    <td>{{ MoneyWords::method($paid->method) }}</td>
                                    <td>{{ MembershipWords::day($paid->receivedOn) }}</td>
                                    <td>{{ MoneyWords::money($paid->amount) }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            </x-record-section>
        </div>
    </div>
</x-layouts.admin>
