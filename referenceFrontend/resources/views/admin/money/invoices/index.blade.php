{{--
    The Invoices page (App\Http\Controllers\Admin\Money\Invoices\ListInvoices, PAY-5, ADM-1): $invoices is
    a page of the API's list, the newest first, and $filters the list's filters
    (App\Http\Controllers\Admin\Money\Invoices\InvoiceFilters). Where an invoice stands and its type are
    rows of chips, each a link that sets or drops one word of the address; whether it is overdue and the
    days it was raised in are fields folded under "Filters" on a phone. The payer is set by a person's
    account page and said in a line. Each row names the invoice by its reference, which leads to its page
    carrying the list's address, so that page steps through this list; then the payer, the type, the day
    it is due, what it comes to, what is owed and where it stands. On a phone the table is a stack of blocks.
    The header offers Saved views and Export of the list's report, with the filters as it takes them
    ($reportFilters).
--}}
@use('App\ApiClient\LedgerInvoiceState')
@use('App\ApiClient\LedgerInvoiceType')
@use('App\Http\Controllers\Admin\Money\Invoices\InvoiceFilters')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $kept = $filters->query();
    $with = static fn (string $name, ?string $value): string => route('admin.invoices.index', array_filter([...$kept, $name => $value], static fn (?string $word): bool => $word !== null));
    $stateChips = [['label' => 'All', 'href' => $with('state', null), 'current' => $filters->state === null]];
    foreach (LedgerInvoiceState::cases() as $state) {
        $stateChips[] = ['label' => MoneyWords::invoiceState($state), 'href' => $with('state', $state->value), 'current' => $filters->state === $state];
    }
    $typeChips = [['label' => 'All types', 'href' => $with('type', null), 'current' => $filters->type === null]];
    foreach (LedgerInvoiceType::cases() as $type) {
        $typeChips[] = ['label' => MoneyWords::invoiceType($type), 'href' => $with('type', $type->value), 'current' => $filters->type === $type];
    }
    $overdue = $filters->overdue === null ? '' : ($filters->overdue ? 'yes' : 'no');
    $listAddress = $filters->address();
    $payer = $filters->personId !== null && $invoices->items !== [] ? $invoices->items[0]->payer->name : null;
@endphp
<x-layouts.admin title="Invoices">
    <x-page-header title="Invoices">
        Every invoice, the newest first. Open one to record a payment, adjust a line or charge the saved card.
        <x-slot:actions>
            <x-admin.list-report :report="\App\Http\Controllers\Admin\Money\Invoices\ListInvoices::REPORT" :filters="$reportFilters" :list="route('admin.invoices.index', [], false)" />
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])
    @if ($filters->personId !== null)
        <p class="mb-3" data-testid="payerFilter">
            {{ $payer !== null ? 'Showing the invoices of '.$payer.'.' : 'Showing the invoices of one person.' }}
            <a href="{{ $with('personId', null) }}">Show everyone's</a>
        </p>
    @endif
    <div class="mb-3" data-testid="invoiceChips">
        <x-chips label="Status" :chips="$stateChips" class="mb-2" data-testid="stateChips" />
        <x-chips label="Type" :chips="$typeChips" data-testid="typeChips" />
    </div>
    <x-filters :action="route('admin.invoices.index')" id="invoiceFilters" :active="count(array_intersect_key($kept, ['overdue' => true, 'raisedFrom' => true, 'raisedBefore' => true]))" label="Filter the invoices" data-testid="invoiceFilters">
        @foreach (array_intersect_key($kept, ['personId' => true, 'state' => true, 'type' => true]) as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <x-choices name="overdue" label="Overdue" :choices="['' => 'Either', 'yes' => 'Overdue', 'no' => 'Not overdue']" :value="$overdue" id="overdue" />
        <div>
            <label class="form-label" for="raisedFrom">Created on or after</label>
            <input type="date" class="form-control" id="raisedFrom" name="raisedFrom" value="{{ $filters->raisedFrom ?? '' }}">
        </div>
        <div>
            <label class="form-label" for="raisedBefore">Created before</label>
            <input type="date" class="form-control" id="raisedBefore" name="raisedBefore" value="{{ $filters->raisedBefore ?? '' }}">
        </div>
    </x-filters>
    <x-card title="Invoices" id="invoicesTitle" flush testid="invoices">
        @if ($invoices->items === [])
            <x-empty testid="noInvoices">{{ $filters->active() > 0 || $filters->personId !== null ? 'No invoice is in this list.' : 'No invoice yet.' }}</x-empty>
        @else
            <x-table label="Invoices" :headings="['Invoice', 'Payer', 'Type', 'Due', 'Total', 'Owed', 'Status']">
                @foreach ($invoices->items as $invoice)
                    <tr data-testid="invoiceRow">
                        <td><a href="{{ route('admin.invoices.show', ['invoiceId' => $invoice->id, InvoiceFilters::FROM => $listAddress]) }}" data-testid="invoiceLink">{{ $invoice->reference }}</a></td>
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
        <x-admin.pager footer :first="$filters->cursor !== null ? route('admin.invoices.index', $kept) : null"
                       :next="$invoices->nextCursor !== null ? route('admin.invoices.index', [...$kept, 'cursor' => $invoices->nextCursor]) : null" label="Pages of the invoices" />
    </x-card>
</x-layouts.admin>
