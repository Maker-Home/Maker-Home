{{--
    The Store (App\Http\Controllers\Admin\Store\ListItems, SVC-1, SVC-3, SVC-7, POR-20, PAY-18): $items is a
    page of the API's list and $cursor the page's cursor. Each row names the item, with its first picture
    small beside it, lazily fetched past the first rows, and a link to its page,
    its type, its prices with how often each is paid, how many of its units are free, and whether it is
    offered (StoreWords). $mayManage draws New item and, on each row, Edit, each opening its form in a modal.
    On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Store\ListItems')
@use('App\Support\Admin\StoreWords')
@use('App\Support\Portal\StoreWords', 'PortalStoreWords')
<x-layouts.admin :title="ListItems::TITLE">
    <x-page-header :title="ListItems::TITLE">
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.store.new') }}" data-mh-modal data-testid="addItem">New item</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Items" id="itemsTitle" flush testid="items">
        @if ($items->items === [])
            <x-empty testid="noItems">No items yet.</x-empty>
        @else
            <x-table label="Items" :headings="[...['Name', 'Type', 'Prices', 'Units', 'Status'], ...($mayManage ? ['Edit'] : [])]" :actions="$mayManage">
                @foreach ($items->items as $item)
                    <tr data-testid="itemRow">
                        <td>
                            <span class="mh-item-name">
                                @php($picture = PortalStoreWords::firstPicture($item))
                                @if ($picture !== null)
                                    <img class="mh-item-name__picture" src="{{ route('admin.store.pictures.show', ['itemId' => $item->id, 'itemPictureId' => $picture->id]) }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="" @if ($loop->index >= ListItems::FIRST_ROWS) loading="lazy" @endif data-testid="itemPicture">
                                @endif
                                <a href="{{ route('admin.store.show', ['itemId' => $item->id]) }}" data-testid="itemName">{{ $item->name }}</a>
                            </span>
                        </td>
                        <td data-testid="itemType">{{ StoreWords::type($item) }}</td>
                        <td data-testid="itemPrices">{{ StoreWords::prices($item->prices) }}</td>
                        <td data-testid="itemUnits">{{ StoreWords::units($item) }}</td>
                        <td data-testid="itemStatus"><span @class(['badge', 'bg-success-lt' => $item->offered, 'bg-secondary-lt' => ! $item->offered])>{{ StoreWords::status($item) }}</span></td>
                        @if ($mayManage)
                            <td>
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.store.edit', ['itemId' => $item->id]) }}" data-mh-modal data-testid="editItem">Edit<span class="visually-hidden"> {{ $item->name }}</span></a>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.store.index') : null" :next="$items->nextCursor !== null ? route('admin.store.index', ['cursor' => $items->nextCursor]) : null" label="Pages of the items" />
    </x-card>
</x-layouts.admin>
