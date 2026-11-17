{{--
    Who holds what (App\Http\Controllers\Admin\Items\ListHoldings, SVC-4, SVC-7, SVC-12): $holdings is a page
    of the API's list, or null where it refused, with $refused its refusal; $items are the services the
    filter offers, $filters the service and the state chosen, and $cursor the page's cursor. Each row names the
    holder, the service with a link to the holding, the unit, where the holding stands, its last paid day and
    what comes next (ItemWords). On a phone the filters fold under one link and the table is a stack of blocks.
--}}
@use('App\ApiClient\RecurringItemState')
@use('App\Http\Controllers\Admin\Items\ListHoldings')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ItemWords')
@php
    $active = ($filters['itemId'] !== '' ? 1 : 0) + ($filters['state'] !== '' ? 1 : 0);
@endphp
<x-layouts.admin :title="ListHoldings::TITLE">
    <x-page-header :title="ListHoldings::TITLE" :back="route('admin.items.index')" back-label="Store">
        Each recurring item a person has, where it stands today and what it is charged next.
    </x-page-header>
    @include('admin.shared.done')
    <x-filters :action="route('admin.items.holdings')" id="holdingFilters" :active="$active" label="Find holdings">
        <div>
            <label class="form-label" for="filterItem">Item</label>
            <select class="form-select" id="filterItem" name="itemId">
                <option value="">All items</option>
                @foreach ($items as $item)
                    <option value="{{ $item->id }}" @selected($filters['itemId'] === $item->id)>{{ $item->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="filterState">Status</label>
            <select class="form-select" id="filterState" name="state">
                <option value="">All statuses</option>
                @foreach (RecurringItemState::cases() as $state)
                    <option value="{{ $state->value }}" @selected($filters['state'] === $state->value)>{{ ItemWords::state($state) }}</option>
                @endforeach
            </select>
        </div>
    </x-filters>
    <x-card title="Holdings" id="holdingsTitle" flush testid="holdings">
        @if ($refused !== null)
            <div class="card-body"><x-refusal :refusal="$refused" /></div>
        @elseif ($holdings->items === [])
            <x-empty testid="noHoldings">{{ $active > 0 ? 'Nobody has a recurring item that fits.' : 'Nobody has a recurring item yet.' }}</x-empty>
        @else
            <x-table label="Holdings" :headings="['Assigned to', 'Item', 'Unit', 'Status', 'Paid through', 'Next']">
                @foreach ($holdings->items as $holding)
                    <tr data-testid="holdingRow">
                        <td><a href="{{ route('admin.people.show', ['personId' => $holding->holder->id]) }}">{{ $holding->holder->name }}</a></td>
                        <td><a href="{{ route('admin.items.holding', ['recurringItemId' => $holding->id]) }}" data-testid="readHolding">{{ $holding->item->name }}</a></td>
                        <td>{{ $holding->unit !== null ? ItemWords::unit($holding->unit) : '—' }}</td>
                        <td><span class="badge {{ ItemWords::stateBadge($holding->state) }}">{{ ItemWords::state($holding->state) }}</span></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td>{{ ItemWords::next($holding) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($holdings !== null)
            <x-admin.pager footer :cursor="$holdings->nextCursor" label="Pages of the holdings" :filters="['itemId', 'state']" />
        @endif
    </x-card>
</x-layouts.admin>
