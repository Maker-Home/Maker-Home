{{--
    The card Recurring (docs/design.md POR-20): everything of the signed-in person's that recurs and has not
    ended, as App\Services\Portal\PortalRecurring reads it once a request: Item, Unit, Amount, Term, Status,
    Paid through, Next charge, and End, or Stop for a donation, each behind an "are you sure". With nothing,
    one sentence. A list the API refused says so in its place, and a refusal of End or Stop is drawn above
    the list. `from` is the page it is drawn on (App\Http\Controllers\Portal\Store\RecurringPage), where End
    and Stop go back to; drawn anywhere but the Store, the card links to the Store. On a phone the list is a
    stack of blocks. The Amount reads Included while an item is included with the member's plan. A row the
    server says may be renewed that was included and is no longer says until when it is theirs, with Keep it,
    which opens the modal that keeps it (App\Http\Controllers\Portal\Store\ShowKeepRecurringItem) and
    names the same parts End does, so its save redraws the card in place.

    The card is a part of the page it is drawn on (RecurringPage::PART). End and Stop act in place
    (public/assets/parts.js): each names the parts of that page its answer redraws, which the page gives as
    `target` (the card first, then what else on the page shows what recurs), and keeps its "are you sure",
    since it ends something. Its refusal is drawn in the row of the item it was about, which the form names
    (EndRecurringItem::ITEM), or above the list where that item is no longer in it. Each End and Stop
    carries its row's version tag as the list read it, but the one refused carries what the kit keeps for
    it (App\Support\Admin\RecordTags).

        <x-recurring from="store" :target="\App\Http\Controllers\Portal\Store\ShowStore::RECURRING" />
--}}
@props(['from' => 'store', 'target'])
@inject('recurring', 'App\Services\Portal\PortalRecurring')
@use('App\Http\Controllers\Portal\Store\EndRecurringItem')
@use('App\Http\Controllers\Portal\Store\RecurringPage')
@use('App\Support\Admin\FormFaults')
@use('App\Support\Admin\IncludedWords')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\StoreWords')
@php
    $page = RecurringPage::tryFrom((string) $from) ?? RecurringPage::Store;
    $endRefused = FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class))->refusalFor(EndRecurringItem::FORM);
    $listRefused = $recurring->refused();
    $rows = $recurring->items();
    $refusedFor = old(EndRecurringItem::ITEM);
    $inRow = $endRefused !== null && in_array($refusedFor, array_map(static fn (\App\ApiClient\RecurringItem $row): string => $row->id, $rows), true);
@endphp
<x-card title="Recurring" id="recurringTitle" part="{{ \App\Http\Controllers\Portal\Store\RecurringPage::PART }}" testid="recurring" :href="$page === RecurringPage::Store ? null : route('portal.store')" more="Store" flush>
    @if ($endRefused !== null && ! $inRow)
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
                    <td data-testid="recurringAmount">{{ IncludedWords::amount($row) }}</td>
                    <td>{{ StoreWords::term($row->term) }}</td>
                    <td>
                        <span class="badge {{ ItemWords::stateBadge($row->state) }}">{{ ItemWords::state($row->state) }}</span>
                        @if ($row->renewable && IncludedWords::noLongerIncluded($row))
                            <div class="text-secondary small" data-testid="recurringNoLongerIncluded">{{ IncludedWords::memberLine($row) }}</div>
                        @endif
                    </td>
                    <td>{{ MembershipWords::day($row->paidThrough) }}</td>
                    <td data-testid="recurringNext">{{ StoreWords::nextCharge($row) }}</td>
                    <td>
                        @if ($row->renewable && IncludedWords::noLongerIncluded($row))
                            <a class="btn btn-sm btn-primary" href="{{ route('portal.store.keep', ['recurringItemId' => $row->id, RecurringPage::FIELD => $page->value]) }}" data-mh-modal data-mh-target="{{ $target }}" data-testid="keepRecurring">Keep it<span class="visually-hidden"> {{ $row->item->name }}</span></a>
                        @endif
                        @if (StoreWords::mayEnd($row))
                            <x-confirm-action :id="'end'.$row->id" testid="endRecurring" :label="StoreWords::end($row)" :title="StoreWords::end($row).' '.$row->item->name.'?'" :confirm="StoreWords::end($row)" small method="put"
                                              :action="route('portal.store.end', ['recurringItemId' => $row->id])" :target="$target"
                                              :etag="$refusedFor === $row->id ? \App\Support\Admin\RecordTags::forForm(request(), EndRecurringItem::FORM, $row->etag) : $row->etag">
                                <x-slot:fields>
                                    <input type="hidden" name="{{ RecurringPage::FIELD }}" value="{{ $page->value }}">
                                    <input type="hidden" name="{{ EndRecurringItem::ITEM }}" value="{{ $row->id }}">
                                </x-slot:fields>
                                <p class="mb-0">{{ StoreWords::endWarning($row) }}</p>
                            </x-confirm-action>
                        @endif
                    </td>
                </tr>
                @if ($inRow && $refusedFor === $row->id)
                    <tr data-testid="endRefused">
                        <td colspan="8" data-label="End"><x-refusal :refusal="$endRefused" /></td>
                    </tr>
                @endif
            @endforeach
        </x-table>
    @endif
</x-card>
