{{--
    The card Recurring (docs/design.md POR-20): everything of the signed-in person's that recurs and has not
    ended, as App\Services\Portal\PortalRecurring reads it once a request: Item, Unit, Amount, Term, Status,
    Paid through, Next charge, and End, or Stop for a donation, each behind an "are you sure". With nothing,
    one sentence. A list the API refused says so in its place, and a refusal of End or Stop is drawn above
    the list. `from` is the page it is drawn on (App\Http\Controllers\Portal\Store\RecurringPage), where End
    and Stop go back to; drawn anywhere but the Store, the card links to the Store. On a phone the list is a
    stack of blocks.
--}}
@props(['from' => 'store'])
@inject('recurring', 'App\Services\Portal\PortalRecurring')
@use('App\Http\Controllers\Portal\Store\EndRecurringItem')
@use('App\Http\Controllers\Portal\Store\RecurringPage')
@use('App\Support\Admin\FormFaults')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\StoreWords')
@php
    $page = RecurringPage::tryFrom((string) $from) ?? RecurringPage::Store;
    $endRefused = FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class))->refusalFor(EndRecurringItem::FORM);
    $listRefused = $recurring->refused();
    $rows = $recurring->items();
@endphp
<x-card title="Recurring" id="recurringTitle" testid="recurring" :href="$page === RecurringPage::Store ? null : route('portal.store')" more="Store" flush>
    @if ($endRefused !== null)
        <div class="card-body pb-0"><x-refusal :refusal="$endRefused" /></div>
    @endif
    @if ($listRefused !== null)
        <div class="card-body"><x-refusal :refusal="$listRefused" /></div>
    @elseif ($rows === [])
        <x-empty testid="nothingRecurring">{{ StoreWords::NOTHING_RECURRING }}</x-empty>
    @else
        <x-table label="Recurring" :headings="['Item', 'Unit', 'Amount', 'Term', 'Status', 'Paid through', 'Next charge', 'Actions']" actions>
            @foreach ($rows as $row)
                <tr data-testid="recurringItem">
                    <td>{{ $row->item->name }}</td>
                    <td data-testid="recurringUnit">{{ $row->unit !== null ? ItemWords::unit($row->unit) : '—' }}</td>
                    <td data-testid="recurringAmount">{{ MembershipWords::money($row->amount) }}</td>
                    <td>{{ StoreWords::term($row->term) }}</td>
                    <td><span class="badge {{ ItemWords::stateBadge($row->state) }}">{{ ItemWords::state($row->state) }}</span></td>
                    <td>{{ MembershipWords::day($row->paidThrough) }}</td>
                    <td data-testid="recurringNext">{{ StoreWords::nextCharge($row) }}</td>
                    <td>
                        @if (StoreWords::mayEnd($row))
                            <x-confirm-action :id="'end'.$row->id" testid="endRecurring" :label="StoreWords::end($row)" :title="StoreWords::end($row).' '.$row->item->name.'?'" :confirm="StoreWords::end($row)" small method="put"
                                              :action="route('portal.store.end', ['recurringItemId' => $row->id])">
                                <x-slot:fields><input type="hidden" name="{{ RecurringPage::FIELD }}" value="{{ $page->value }}"></x-slot:fields>
                                <p class="mb-0">{{ StoreWords::endWarning($row) }}</p>
                            </x-confirm-action>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
</x-card>
