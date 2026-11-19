{{--
    The Invoices page (App\Http\Controllers\Admin\Money\Invoices\ListInvoices, PAY-5, ADM-1): $invoices is
    a page of the API's list, the newest first. Over it stands the list's bar (<x-list-bar>, $bar), drawn
    from what the list declares (App\Http\Controllers\Admin\Money\Invoices\InvoiceList): Views, with its
    built-in views and the saved views of the list's report; then one form with Status, Type, Overdue and
    Created, sent by its one Apply; then Clear all. Export of the list's report, with every filter of the
    address, stands in the header, drawn disabled for a person who may not run reports. A refusal of
    Export, or of a saved view's Save view, Share, Unshare or Delete, is shown above the bar. The payer,
    which a person's account page sets, has no pill: it is said in a line, with Show everyone's, which
    clears it. Each row names the invoice by its reference, which leads to its page carrying the list's
    address ($bar->from), so that page steps through this list; then the payer, the type, the day it is
    due, what it comes to, what is owed and where it stands. On a phone the table is a stack of blocks.
    The line that says a filter was set from another page is a part (ListBar::ELSEWHERE), and its link
    that drops the filter redraws it in place with the list's bar and results.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $firstPage = $cursor !== null ? route('admin.invoices.index', $kept) : null;
@endphp
<x-layouts.admin title="Invoices">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Invoices">
        Every invoice, the newest first. Open one to record a payment, adjust a line or charge the saved card.
        <x-slot:actions>
            @if ($bar->export !== null)
                <x-admin.list-export :report="$bar->export->report" :parameters="$bar->export->parameters" :sort="$bar->export->sort" :list="$bar->export->list" />
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
        @foreach ($bar->setElsewhere as $payer)
            <p class="mb-3" data-testid="payerFilter">
                {{ $invoices->items !== [] ? 'Showing the invoices of '.$invoices->items[0]->payer->name.'.' : 'Showing the invoices of one person.' }}
                <a href="{{ $payer->clear }}" data-mh-target="listElsewhere listBar listResults listExport">Show everyone's</a>
            </p>
        @endforeach
    </div>

    <x-list-bar :bar="$bar" label="Invoices" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Invoices" id="invoicesTitle" flush testid="invoices">
            @if ($invoices->items === [])
                <x-empty testid="noInvoices">{{ $filtered ? 'No invoice is in this list.' : 'No invoice yet.' }}</x-empty>
            @else
                <x-table label="Invoices" :headings="['Invoice', 'Payer', 'Type', 'Due', 'Total', 'Owed', 'Status']">
                    @foreach ($invoices->items as $invoice)
                        <tr data-testid="invoiceRow">
                            <td><a href="{{ route('admin.invoices.show', ['invoiceId' => $invoice->id, ...$bar->from]) }}" data-testid="invoiceLink">{{ $invoice->reference }}</a></td>
                            <td>{{ $invoice->payer->name }}</td>
                            <td>{{ MoneyWords::invoiceType($invoice->type) }}</td>
                            <td>{{ MembershipWords::day($invoice->dueOn) }}</td>
                            <td data-testid="invoiceTotal">{{ MoneyWords::money($invoice->total) }}</td>
                            <td data-testid="invoiceOwed">{{ MoneyWords::money($invoice->owed) }}</td>
                            <td>
                                <span class="{{ MoneyWords::invoiceBadge($invoice->state) }}">{{ MoneyWords::invoiceState($invoice->state) }}</span>
                                @if ($invoice->overdue)
                                    <span class="badge bg-danger-lt" data-testid="overdue">Overdue</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage"
                           :next="$invoices->nextCursor !== null ? route('admin.invoices.index', [...$kept, 'cursor' => $invoices->nextCursor]) : null" label="Pages of the invoices" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
