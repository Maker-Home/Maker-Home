{{--
    The Store (App\Http\Controllers\Admin\Store\ListItems, SVC-1, SVC-3, SVC-7, POR-20, PAY-18): $items is a
    page of the API's list and $cursor the page's cursor. Each row names the item, with its first picture
    small beside it, lazily fetched past the first rows, and a link to its page,
    its type, its prices with how often each is paid, how many of its units are free, and whether it is
    offered (StoreWords). New item and, on each row, Edit each open the item's form in a modal, and are drawn disabled, with
    the kit's sentence, for a person who may not make the item or change it.
    On a phone the table is a stack of blocks. Edit's save comes back to the list as the person had it and
    redraws it in place (itemsList), with its sentence as the notice; a new item saved goes to its own page.
    It loads assets/formFits.js, which the form shows and hides its fields by.
--}}
@use('App\Http\Controllers\Admin\Store\ListItems')
@use('App\Support\Admin\StoreWords')
@use('App\Support\Portal\StoreWords', 'PortalStoreWords')
<x-layouts.admin :title="ListItems::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListItems::TITLE">
        <x-slot:actions>
            <x-permitted-action operation="createItem" label="New item" testid="addItem">
                <a class="btn btn-primary" href="{{ route('admin.store.new') }}" data-mh-modal data-mh-target="itemsList" data-testid="addItem">New item</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Items" id="itemsTitle" part="itemsList" flush testid="items">
        @if ($items->items === [])
            <x-empty testid="noItems">No items yet.</x-empty>
        @else
            <x-table label="Items" :headings="['Name', 'Type', 'Prices', 'Units', 'Status', 'Edit']" actions>
                @foreach ($items->items as $item)
                    <tr data-testid="itemRow">
                        <td>
                            <span class="mh-item-name">
                                @php($picture = PortalStoreWords::firstPicture($item))
                                @if ($picture !== null)
                                    <img class="mh-item-name__picture" src="{{ route('store.picture', ['itemId' => $item->id, 'itemPictureId' => $picture->id]) }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="" @if ($loop->index >= ListItems::FIRST_ROWS) loading="lazy" @endif data-testid="itemPicture">
                                @endif
                                <a href="{{ route('admin.store.show', ['itemId' => $item->id]) }}" data-testid="itemName">{{ $item->name }}</a>
                            </span>
                        </td>
                        <td data-testid="itemType">{{ StoreWords::type($item) }}</td>
                        <td data-testid="itemPrices">{{ StoreWords::prices($item->prices) }}</td>
                        <td data-testid="itemUnits">{{ StoreWords::units($item) }}</td>
                        <td data-testid="itemStatus"><span @class(['badge', 'bg-success-lt' => $item->offered, 'bg-secondary-lt' => ! $item->offered])>{{ StoreWords::status($item) }}</span></td>
                        <td>
                            <x-permitted-action operation="changeItem" label="Edit" testid="editItem" small>
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.store.edit', ['itemId' => $item->id]) }}" data-mh-modal data-mh-target="itemsList" data-testid="editItem">Edit<span class="visually-hidden"> {{ $item->name }}</span></a>
                            </x-permitted-action>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$items" target="itemsList" footer :first="$cursor !== null ? route('admin.store.index') : null" :previous="$items->previousCursor !== null ? route('admin.store.index', ['cursor' => $items->previousCursor]) : null" :next="$items->nextCursor !== null ? route('admin.store.index', ['cursor' => $items->nextCursor]) : null" label="Pages of the items" />
    </x-card>
</x-layouts.admin>
