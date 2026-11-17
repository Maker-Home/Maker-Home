{{--
    The Services page (App\Http\Controllers\Admin\Items\ListItems, SVC-1, SVC-3, SVC-7): $items is a
    page of the API's list and $cursor the page's cursor. Each row names the service, its prices with how often
    each is charged, who may take it, its grace, how many units are free for one that hands out numbered units,
    and whether it may be taken now (ItemWords). $mayManage draws Add a service and, on each row, Change,
    each opening its form in a modal; $seesUnits draws Units for a service with numbered units; $listsHoldings
    draws Who holds what. On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ItemWords')
<x-layouts.admin title="Services">
    <x-page-header title="Services">
        What members pay for beside their membership, such as storage. Each is charged on the member's billing day, with their membership.
        @if ($mayManage || $listsHoldings)
            <x-slot:actions>
                @if ($listsHoldings)
                    <a class="btn btn-outline-primary" href="{{ route('admin.items.holdings') }}" data-testid="whoHoldsWhat">Who holds what</a>
                @endif
                @if ($mayManage)
                    <a class="btn btn-primary" href="{{ route('admin.items.new') }}" data-mh-modal data-testid="addItem">Add a service</a>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Services" id="itemsTitle" flush testid="services">
        @if ($items->items === [])
            <x-empty testid="noItems">No service yet. Members have nothing to take beside their membership.</x-empty>
        @else
            <x-table label="Services" :headings="[...['Name', 'Price', 'Who takes it', 'Grace period', 'Units', 'Offered'], ...($mayManage || $seesUnits ? ['Actions'] : [])]" :actions="$mayManage || $seesUnits">
                @foreach ($items->items as $item)
                    <tr data-testid="itemRow">
                        <td>{{ $item->name }}</td>
                        <td>{{ ItemWords::prices($item->terms) }}</td>
                        <td>{{ ItemWords::takenBy($item->takenBy) }}</td>
                        <td>{{ MembershipWords::grace($item->gracePeriodSeconds) }}</td>
                        <td data-testid="itemFree">{{ ItemWords::freeUnits($item) ?? 'Not numbered' }}</td>
                        <td data-testid="itemOffered">{{ $item->offered ? 'Yes' : 'No' }}</td>
                        @if ($mayManage || $seesUnits)
                            <td>
                                <div class="btn-list">
                                    @if ($mayManage)
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.items.edit', ['itemId' => $item->id]) }}" data-mh-modal data-testid="changeItem">Edit<span class="visually-hidden"> {{ $item->name }}</span></a>
                                    @endif
                                    @if ($seesUnits && $item->numbered)
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.items.units', ['itemId' => $item->id]) }}" data-testid="itemUnits">Units<span class="visually-hidden"> of {{ $item->name }}</span></a>
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.items.index') : null" :next="$items->nextCursor !== null ? route('admin.items.index', ['cursor' => $items->nextCursor]) : null" label="Pages of the services" />
    </x-card>
</x-layouts.admin>
