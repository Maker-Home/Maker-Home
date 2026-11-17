{{--
    The Billing runs page (App\Http\Controllers\Admin\Money\Billing\ListBillingRuns, PAY-6, PAY-33,
    R636): $runs a page of the API's list, or its refusal, drawn in place of the list; $from and $to the
    days it covers, which the filters change; $cursor the page's cursor. Each row is one payer on one day:
    what the run did, as a badge, why, the payer where the caller may be given them, the invoice it raised
    and the charge it ordered, with where that charge stands now. On a phone the table is a stack of
    blocks.
--}}
@use('App\ApiClient\PaymentsChargeState')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
@php
    $kept = ['from' => $from, 'to' => $to];
@endphp
<x-layouts.admin title="Billing runs">
    <x-page-header title="Billing runs">
        What each day's billing did for each payer: charged, invoiced, skipped or failed, and why.
        <x-slot:actions>
            <a class="btn btn-outline-secondary" href="{{ route('admin.billing.renewals') }}" data-testid="toRenewals">Upcoming renewals</a>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-filters :action="route('admin.billing.runs')" id="runFilters" :active="0" label="Filter the billing runs" data-testid="runFilters">
        <div>
            <label class="form-label" for="from">From</label>
            <input type="date" class="form-control" id="from" name="from" value="{{ $from }}">
        </div>
        <div>
            <label class="form-label" for="to">To</label>
            <input type="date" class="form-control" id="to" name="to" value="{{ $to }}">
        </div>
    </x-filters>
    <x-card title="Billing runs" id="runsTitle" flush testid="billingRuns">
        @if ($runs instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$runs" /></div>
        @elseif ($runs->items === [])
            <x-empty testid="noRuns">No billing ran for anyone from {{ MembershipWords::day($from) }} to {{ MembershipWords::day($to) }}.</x-empty>
        @else
            <x-table label="Billing runs" :headings="['Day', 'Payer', 'Result', 'Why', 'Invoice', 'Charge']">
                @foreach ($runs->items as $run)
                    <tr data-testid="runRow">
                        <td>{{ MembershipWords::day($run->onDay) }}</td>
                        <td>
                            @if ($run->payerPersonId !== null)
                                <a href="{{ route('admin.billing.payer', ['personId' => $run->payerPersonId]) }}" data-testid="runPayer">The payer</a>
                            @else
                                <span class="text-secondary">Not shown to you</span>
                            @endif
                        </td>
                        <td><span class="{{ BillingWords::runBadge($run->outcome) }}" data-testid="runOutcome">{{ BillingWords::runOutcome($run->outcome) }}</span></td>
                        <td>{{ $run->words }}</td>
                        <td>
                            @if ($run->invoiceId !== null)
                                <a href="{{ route('admin.invoices.show', ['invoiceId' => $run->invoiceId]) }}" data-testid="runInvoice">The invoice</a>
                            @else
                                <span class="text-secondary">None</span>
                            @endif
                        </td>
                        <td>
                            @if ($run->chargeId !== null)
                                <a @class(['text-danger' => $run->chargeState === PaymentsChargeState::Failed]) href="{{ route('admin.charges.show', ['chargeId' => $run->chargeId]) }}" data-testid="runCharge">{{ $run->chargeState !== null ? MoneyWords::chargeState($run->chargeState) : 'The charge' }}</a>
                            @else
                                <span class="text-secondary">None</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if (! $runs instanceof ShownRefusal)
            <x-admin.pager footer :first="$cursor !== null ? route('admin.billing.runs', $kept) : null"
                           :next="$runs->nextCursor !== null ? route('admin.billing.runs', [...$kept, 'cursor' => $runs->nextCursor]) : null" label="Pages of the billing runs" />
        @endif
    </x-card>
</x-layouts.admin>
