{{--
    The Store (App\Http\Controllers\Admin\Store\ListItems, SVC-1, SVC-3, SVC-7, POR-20, PAY-18): $items is a
    page of the API's list and $cursor the page's cursor. Each row names the item, with its first picture
    small beside it, lazily fetched past the first rows, and a link to its page with the list's address
    ($from), so that page steps through the list, its type, its prices with how often each is paid, how many
    of its units are free, whether it is offered, and whether the Store shows it, Yes or No (StoreWords,
    SVC-13). New item leads to the new item's page, drawn disabled, with the kit's sentence, for a person
    who may not make an item. On a phone the table is a stack of blocks.
--}}
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\Store\ListItems')
@use('App\Support\Admin\StoreWords')
@use('App\Support\Portal\StoreWords', 'PortalStoreWords')
<x-layouts.admin :title="ListItems::TITLE">
    <x-page-header :title="ListItems::TITLE">
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.store.new')" testid="addItem" operation="createItem">New item</x-button>
        </x-slot:actions>
    </x-page-header>
    <x-card title="Items" id="itemsTitle" part="itemsList" flush testid="items">
        @if ($items->items === [])
            <x-empty testid="noItems">No items yet.</x-empty>
        @else
            <x-table label="Items" :headings="['Name', 'Type', 'Prices', 'Units', 'Status', 'Shown in the Store']">
                @foreach ($items->items as $item)
                    <tr data-testid="itemRow">
                        <td>
                            <span class="mh-item-name">
                                @php($picture = PortalStoreWords::firstPicture($item))
                                @if ($picture !== null)
                                    <img class="mh-item-name__picture" src="{{ route('store.picture', ['itemId' => $item->id, 'itemPictureId' => $picture->id]) }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="" @if ($loop->index >= ListItems::FIRST_ROWS) loading="lazy" @endif data-testid="itemPicture">
                                @endif
                                <a href="{{ route('admin.store.show', ['itemId' => $item->id, ...$from]) }}" data-testid="itemName">{{ $item->name }}</a>
                            </span>
                        </td>
                        <td data-testid="itemType">{{ StoreWords::type($item) }}</td>
                        <td data-testid="itemPrices">{{ StoreWords::prices($item->prices) }}</td>
                        <td data-testid="itemUnits">{{ StoreWords::units($item) }}</td>
                        <td data-testid="itemStatus"><x-status :tone="$item->offered ? Tone::Success : Tone::Neutral">{{ StoreWords::status($item) }}</x-status></td>
                        <td data-testid="itemShown">{{ StoreWords::shown($item) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$items" target="itemsList" footer :first="$cursor !== null ? route('admin.store.index') : null" :previous="$items->previousCursor !== null ? route('admin.store.index', ['cursor' => $items->previousCursor]) : null" :next="$items->nextCursor !== null ? route('admin.store.index', ['cursor' => $items->nextCursor]) : null" label="Pages of the items" />
    </x-card>
</x-layouts.admin>
