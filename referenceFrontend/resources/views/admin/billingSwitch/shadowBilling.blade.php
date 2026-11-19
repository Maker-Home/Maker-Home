{{--
    The Shadow billing page (App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges, MIG-15, MIG-40):
    $rows a page of the API's list, or its refusal, drawn in place of the list; $filters the first and the
    last day and the difference chosen; $mayRunReports whether the header's link to the report works, and
    it is drawn disabled where not; $invoiceLinks the address of each invoice the person may open, by its
    id, where a row's invoice is a link, and plain words otherwise. Each row is one term: its day, who pays,
    what this system would have charged, what the source charged, with tax as its own amount, and how the
    two differ. A row with nothing expected, or nothing charged yet, says so. On a phone the table is a
    stack of blocks.
--}}
@use('App\ApiClient\ShadowChargeDifference')
@use('App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges')
@use('App\Http\Controllers\Admin\BillingSwitch\ShadowChargeFilters')
@use('App\Http\Controllers\Admin\BillingSwitch\ShadowChargeWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
@php
    $kept = $filters->query();
    $chosen = $filters->difference instanceof ShadowChargeDifference ? $filters->difference->value : $filters->difference;
@endphp
<x-layouts.admin :title="ListShadowCharges::TITLE">
    <x-page-header :title="ListShadowCharges::TITLE">
        What this system would have charged for each membership the source still bills, beside what the source charged. Nothing is charged here.
        <x-slot:actions>
            <x-permitted-action :when="$mayRunReports" label="Open report" testid="openReport">
                <a class="btn btn-outline-secondary" href="{{ route('admin.reports.show', ['reportKey' => ListShadowCharges::REPORT]) }}" data-testid="openReport">Open report</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <x-filters :action="route('admin.billingSwitch.shadowBilling')" id="shadowFilters" :active="$filters->active()" label="Filter the shadow billing" data-testid="shadowFilters">
        <div>
            <label class="form-label" for="from">From</label>
            <input type="date" class="form-control" id="from" name="from" value="{{ $filters->from ?? '' }}">
        </div>
        <div>
            <label class="form-label" for="until">Until</label>
            <input type="date" class="form-control" id="until" name="until" value="{{ $filters->until ?? '' }}">
        </div>
        <div>
            <label class="form-label" for="difference">Difference</label>
            <select class="form-select" id="difference" name="difference">
                <option value="">All rows</option>
                <option value="{{ ShadowChargeFilters::ANY }}" @selected($chosen === ShadowChargeFilters::ANY)>Any difference</option>
                @foreach (ShadowChargeDifference::cases() as $difference)
                    <option value="{{ $difference->value }}" @selected($chosen === $difference->value)>{{ ShadowChargeWords::difference($difference) }}</option>
                @endforeach
            </select>
        </div>
    </x-filters>
    <x-card :title="ListShadowCharges::TITLE" id="shadowTitle" flush testid="shadowCharges">
        @if ($rows instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$rows" /></div>
        @elseif ($rows->items === [])
            <x-empty testid="noShadowCharges">{{ $filters->active() > 0 ? 'No row fits these filters.' : 'Shadow billing has nothing to compare yet.' }}</x-empty>
        @else
            <x-table label="Shadow billing" :headings="['Day', 'Member', 'Expected', 'Charged at the source', 'Difference']">
                @foreach ($rows->items as $row)
                    <tr data-testid="shadowRow">
                        <td>{{ MembershipWords::day($row->onDay) }}</td>
                        <td data-testid="shadowPayer">{{ $row->payer->name }}</td>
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
                                <span class="{{ ShadowChargeWords::badge($difference) }}">{{ ShadowChargeWords::difference($difference) }}</span>
                            @empty
                                <span class="badge {{ $row->charged === null ? 'bg-secondary-lt' : 'bg-success-lt' }}">{{ ShadowChargeWords::noDifference($row) }}</span>
                            @endforelse
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if (! $rows instanceof ShownRefusal)
            <x-admin.pager footer :first="$filters->cursor !== null ? route('admin.billingSwitch.shadowBilling', $kept) : null"
                           :next="$rows->nextCursor !== null ? route('admin.billingSwitch.shadowBilling', [...$kept, 'cursor' => $rows->nextCursor]) : null" label="Pages of the shadow billing" />
        @endif
    </x-card>
</x-layouts.admin>
