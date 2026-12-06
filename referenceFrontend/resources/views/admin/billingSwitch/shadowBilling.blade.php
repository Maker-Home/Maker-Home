{{--
    The Shadow billing page (App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges, MIG-15, MIG-40,
    ADM-1): $rows a page of the API's list, or null where the API refused, with $refusal then, shown above
    the rows; $cursor the page's cursor, and $kept the address's filters, for the pager. Over it stands the
    list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\BillingSwitch\ShadowChargeList): one form with Day and Difference, sent by
    its one Apply, then Clear all. $filtered says whether a filter is set. The header's link to the report is drawn
    disabled where the person may not read reports; $invoiceLinks the address of
    each invoice the person may open, by its id, where a row's invoice is a link, and plain words
    otherwise. Each row is one term: its day, who pays, what this system would have charged, what the
    source charged, with tax as its own amount, and how the two differ. A row with nothing expected, or
    nothing charged yet, says so. On a phone the table is a stack of blocks.
--}}
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges')
@use('App\Http\Controllers\Admin\BillingSwitch\ShadowChargeWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin :title="ListShadowCharges::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListShadowCharges::TITLE">
        What this system would have charged for each membership the source still bills, beside what the source charged. Nothing is charged here.
        <x-slot:actions>
            <x-button :href="route('admin.reports.show', ['reportKey' => ListShadowCharges::REPORT])" testid="openReport" operation="readReport">Open report</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-list-bar :bar="$bar" label="Shadow billing" class="mb-3" />

    <x-list-bar.results>
        <x-card :title="ListShadowCharges::TITLE" id="shadowTitle" flush testid="shadowCharges">
            @if ($refusal !== null)
                <div class="card-body"><x-refusal :refusal="$refusal" /></div>
            @elseif ($rows->items === [])
                <x-empty testid="noShadowCharges">{{ $filtered ? 'No row fits these filters.' : 'Shadow billing has nothing to compare yet.' }}</x-empty>
            @else
                <x-table label="Shadow billing" :headings="['Day', 'Member', 'Expected', 'Charged at the source', 'Difference']">
                    @foreach ($rows->items as $row)
                        <tr data-testid="shadowRow">
                            <td>{{ MembershipWords::day($row->onDay) }}</td>
                            <td data-testid="shadowPayer"><x-person-link :person="$row->payer" /></td>
                            <td data-testid="shadowExpected">
                                @if ($row->expected === null)
                                    <span class="text-secondary">Nothing expected</span>
                                @else
                                    {{ MoneyWords::money($row->expected->total) }}
                                    <div class="small text-secondary">{{ MoneyWords::money($row->expected->beforeTax) }} before tax, {{ MoneyWords::money($row->expected->tax) }} tax</div>
                                @endif
                            </td>
                            <td data-testid="shadowCharged">
                                @if ($row->charged === null)
                                    <span class="text-secondary">Not charged yet</span>
                                @else
                                    {{ MoneyWords::money($row->charged->total) }}
                                    <div class="small text-secondary">{{ MoneyWords::money($row->charged->beforeTax) }} before tax, {{ MoneyWords::money($row->charged->tax) }} tax</div>
                                    <div class="small text-secondary">
                                        @if (isset($invoiceLinks[$row->charged->invoiceId]))
                                            <a href="{{ $invoiceLinks[$row->charged->invoiceId] }}" data-testid="shadowInvoice">Invoice of {{ MembershipWords::day($row->charged->raisedOn) }}</a>,
                                        @else
                                            Invoice of {{ MembershipWords::day($row->charged->raisedOn) }},
                                        @endif
                                        {{ MoneyWords::money($row->charged->paid) }} paid
                                    </div>
                                @endif
                            </td>
                            <td data-testid="shadowDifference">
                                @forelse ($row->differences as $difference)
                                    <x-status :tone="ShadowChargeWords::tone($difference)">{{ ShadowChargeWords::difference($difference) }}</x-status>
                                @empty
                                    <x-status :tone="$row->charged === null ? Tone::Neutral : Tone::Success">{{ ShadowChargeWords::noDifference($row) }}</x-status>
                                @endforelse
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$rows" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.billingSwitch.shadowBilling', $kept) : null"
                           :previous="$rows !== null && $rows->previousCursor !== null ? route('admin.billingSwitch.shadowBilling', [...$kept, 'cursor' => $rows->previousCursor]) : null"
                           :next="$rows !== null && $rows->nextCursor !== null ? route('admin.billingSwitch.shadowBilling', [...$kept, 'cursor' => $rows->nextCursor]) : null" label="Pages of the shadow billing" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
