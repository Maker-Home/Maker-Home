{{--
    The Billing runs page (App\Http\Controllers\Admin\Money\Billing\ListBillingRuns, PAY-6, PAY-33,
    R636, ADM-1): $runs a page of the API's list, or null where the API refused, with $refusal then, shown
    above the rows; $from and $until the days it covers; $cursor the page's cursor and $kept the address's
    filters, for the pager. Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list
    declares (App\Http\Controllers\Admin\Money\Billing\BillingRunList): one form with Ran, sent by its
    one Apply, then Clear all. Where the address sets no day ($byDefault), a line under the bar says which
    days are shown. Each row is one payer on one day: what the run did, as a badge, why, the payer where the
    caller may be given them, the invoice it raised and the charge it ordered, with where that charge
    stands now. On a phone the table is a stack of blocks.
--}}
@use('App\ApiClient\PaymentsChargeState')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Billing runs">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Billing runs">
        What each day's billing did for each payer: charged, invoiced, skipped or failed, and why.
        <x-slot:actions>
            <a class="btn btn-outline-secondary" href="{{ route('admin.billing.renewals') }}" data-testid="toRenewals">Upcoming renewals</a>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')

    <x-list-bar :bar="$bar" label="Billing runs" class="mb-3" />
    <x-list-bar.results>
        @if ($byDefault)
            <p class="text-secondary" data-testid="daysShown">Showing the runs from {{ MembershipWords::day($from) }} to {{ MembershipWords::day($until) }}.</p>
        @endif
        <x-card title="Billing runs" id="runsTitle" flush testid="billingRuns">
            @if ($refusal !== null)
                <div class="card-body"><x-refusal :refusal="$refusal" /></div>
            @elseif ($runs->items === [])
                <x-empty testid="noRuns">No billing ran for anyone from {{ MembershipWords::day($from) }} to {{ MembershipWords::day($until) }}.</x-empty>
            @else
                <x-table label="Billing runs" :headings="['Day', 'Payer', 'Result', 'Why', 'Invoice', 'Charge']">
                    @foreach ($runs->items as $run)
                        <tr data-testid="runRow">
                            <td>{{ MembershipWords::day($run->onDay) }}</td>
                            <td>
                                @if ($run->payer !== null)
                                    <a href="{{ route('admin.billing.payer', ['personId' => $run->payer->id]) }}" data-testid="runPayer">The payer</a>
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
            <x-admin.pager :list="$runs" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.billing.runs', $kept) : null"
                           :previous="$runs !== null && $runs->previousCursor !== null ? route('admin.billing.runs', [...$kept, 'cursor' => $runs->previousCursor]) : null"
                           :next="$runs !== null && $runs->nextCursor !== null ? route('admin.billing.runs', [...$kept, 'cursor' => $runs->nextCursor]) : null" label="Pages of the billing runs" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
