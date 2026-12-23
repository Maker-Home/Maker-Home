{{--
    The Store's list of items (SVC-1, SVC-13): $items is a page of the API's list and $cursor the page's cursor.
    Each row links to the item's page with the list's address ($from), so that page steps through the list; the
    pictures past the first rows are fetched lazily. New item is drawn disabled, with the kit's sentence, for a
    person who may not make an item.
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
                                <x-picture class="mh-item-name__picture" :picture="$picture" public :lazy="$loop->index >= ListItems::FIRST_ROWS" testid="itemPicture" />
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
        <x-pager :list="$items" target="itemsList" footer :first="$cursor !== null ? route('admin.store.index') : null" :previous="$items->previousCursor !== null ? route('admin.store.index', ['cursor' => $items->previousCursor]) : null" :next="$items->nextCursor !== null ? route('admin.store.index', ['cursor' => $items->nextCursor]) : null" label="Pages of the items" />
    </x-card>
</x-layouts.admin>
