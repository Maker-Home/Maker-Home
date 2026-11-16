{{--
    One invoice (App\Http\Controllers\Admin\Money\Invoices\ShowInvoice, PAY-5, PAY-19, ADM-1, W-15). The
    header names it by its reference, with where it stands, and leads back to the list it was opened from
    ($list, or the whole list). Opened from the list, $neighbors steps to the invoice before and after,
    with its place and the total, or says it is no longer in the list. The actions: Record a payment made
    outside ($mayRecordPayment) in a modal, and Charge the saved card ($mayCharge), an "are you sure" box
    that names what is owed and the payer and carries $chargeKey. The summary stands beside the lines,
    each with its price, its taxes, what voids and amounts waived took off it, what was paid and given
    back of it and what is owed, each line's corrections under it, and Adjust ($mayAdjust) opening its
    form in a modal; then the payments that paid it, each leading to its page.
--}}
@use('App\Http\Controllers\Admin\Money\Invoices\InvoiceFilters')
@use('App\Http\Controllers\Admin\Money\Invoices\ShowInvoice')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $title = 'Invoice '.$invoice->reference;
    $backTo = $list !== null ? $list->address() : route('admin.invoices.index');
    $from = $list !== null ? [InvoiceFilters::FROM => $list->address()] : [];
@endphp
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" :back="$backTo" back-label="Invoices">
        <span class="{{ MoneyWords::invoiceBadge($invoice->state) }}" data-testid="invoiceState">{{ MoneyWords::invoiceState($invoice->state) }}</span>
        @if ($invoice->overdue)
            <span class="badge bg-danger-lt" data-testid="overdue">Overdue</span>
        @endif
        @if ($mayRecordPayment)
            <x-slot:actions>
                <a class="btn btn-outline-primary" href="{{ route('admin.invoices.payment', ['invoiceId' => $invoice->id]) }}" data-mh-modal data-testid="recordPayment">Record a payment</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @if ($list !== null && $neighbors !== null)
        <nav class="d-flex flex-wrap align-items-center gap-2 mb-3" aria-label="Step through the list" data-testid="stepping">
            @if ($neighbors->previous !== null)
                <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.invoices.show', ['invoiceId' => $neighbors->previous->id, ...$from]) }}" rel="prev" data-testid="previous">Previous: {{ $neighbors->previous->name }}</a>
            @endif
            <span class="text-secondary" data-testid="place">
                @if (! $neighbors->inList)
                    This invoice is no longer in the list.
                @elseif ($neighbors->place !== null && $neighbors->total !== null)
                    {{ $neighbors->place }} of {{ $neighbors->totalIsMore ? 'more than '.number_format($neighbors->total) : number_format($neighbors->total) }}
                @endif
            </span>
            @if ($neighbors->next !== null)
                <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.invoices.show', ['invoiceId' => $neighbors->next->id, ...$from]) }}" rel="next" data-testid="next">Next: {{ $neighbors->next->name }}</a>
            @endif
        </nav>
    @endif
    @include('admin.shared.done')
    @if ($invoice->broughtByImport)
        <div class="alert alert-info" role="status" data-testid="imported">The import brought this invoice. While the system it came from still bills it, it takes no payment here.</div>
    @endif
    @if ($mayCharge)
        <div class="mb-3" data-testid="chargeBox">
            @include('admin.shared.formRefusal', ['form' => ShowInvoice::CHARGE_FORM])
            <x-confirm-action id="chargeInvoice" testid="chargeForm" label="Charge the saved card" tone="primary"
                              :title="'Charge '.MoneyWords::money($invoice->owed).' to '.$invoice->payer->name.'\'s saved card?'" :confirm="'Charge '.MoneyWords::money($invoice->owed)"
                              :action="route('admin.invoices.charge', ['invoiceId' => $invoice->id])" :open="$faults->refusalFor(ShowInvoice::CHARGE_FORM) !== null">
                <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $chargeKey }}"></x-slot:fields>
                <p class="text-secondary">The payment company charges the card {{ $invoice->payer->name }} saved for renewals, for what this invoice still owes. You may be asked to confirm it is you.</p>
            </x-confirm-action>
        </div>
    @endif
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" testid="summary">
                <dl class="mb-0">
                    <dt>Paid by</dt><dd><a href="{{ route('admin.people.show', ['personId' => $invoice->payer->id]) }}" data-testid="payer">{{ $invoice->payer->name }}</a></dd>
                    <dt>Type</dt><dd>{{ MoneyWords::invoiceType($invoice->type) }}</dd>
                    @if ($invoice->reason !== null)
                        <dt>Why</dt><dd data-testid="reason">{{ $invoice->reason }}</dd>
                    @endif
                    <dt>Raised</dt><dd><x-moment :at="$invoice->raisedAt" /></dd>
                    <dt>Due</dt><dd>{{ MembershipWords::day($invoice->dueOn) }}</dd>
                    <dt>Total</dt><dd data-testid="total">{{ MoneyWords::money($invoice->total) }}</dd>
                    <dt>Of which tax</dt><dd>{{ MoneyWords::money($invoice->tax) }}</dd>
                    <dt>Paid</dt><dd data-testid="paid">{{ MoneyWords::money($invoice->paid) }}</dd>
                    <dt>Owed</dt><dd @class(['mb-0' => ! $invoice->blocksRegistrations]) data-testid="owed">{{ MoneyWords::money($invoice->owed) }}</dd>
                    @if ($invoice->blocksRegistrations)
                        <dt>Registrations</dt><dd class="mb-0" data-testid="blocks">Blocked until it is paid</dd>
                    @endif
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="Lines" id="linesTitle" flush testid="lines">
            <x-table label="Lines" :headings="['Line', 'Price', 'Tax', 'Taken off', 'Paid', 'Given back', 'Owed', 'Where it stands']" :actions="$mayAdjust">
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
                        @if ($mayAdjust)
                            <td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.invoices.adjust', ['invoiceId' => $invoice->id, 'lineId' => $line->id]) }}" data-mh-modal data-testid="adjustLine">Adjust<span class="visually-hidden"> {{ $line->words }}</span></a></td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        </x-card>
        <x-card title="Payments" id="paymentsTitle" flush testid="invoicePayments">
            @if ($invoice->payments === [])
                <x-empty testid="unpaid">Nothing has paid this invoice yet.</x-empty>
            @else
                <x-table label="Payments of this invoice" :headings="['Payment', 'How', 'Received', 'Paid of this invoice']">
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
    </x-split>
</x-layouts.admin>
