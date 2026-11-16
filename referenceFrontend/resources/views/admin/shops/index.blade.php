{{--
    The Shops page (App\Http\Controllers\Admin\Shops\ListShops, ACC-29, D126): $shops is a page of the
    API's list, by name, retired ones marked, and $cursor the page's cursor. A shop groups the tools and
    areas a shop steward looks after: a system admin makes it here and then gives a role limited to it.
    $mayManage draws Add shop, Rename and Retire. On a phone the table is a stack of blocks.
--}}
<x-layouts.admin title="Shops">
    <x-page-header title="Shops">
        A shop is a group of tools and areas that a shop steward looks after, such as the wood shop. Give a steward a role limited to their shop.
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.shops.new') }}" data-mh-modal data-testid="addShop">Add shop</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Shops" id="shopsTitle" flush testid="shops">
        @if ($shops->items === [])
            <x-empty testid="noShops">No shop yet. Tools and areas without a shop are looked after by a system admin.</x-empty>
        @else
            <x-table label="Shops" :headings="['Name', 'Status']" :actions="$mayManage">
                @foreach ($shops->items as $shop)
                    <tr data-testid="shopRow">
                        <td>{{ $shop->name }}</td>
                        <td>{{ $shop->retiredAt === null ? 'In use' : 'Retired' }}</td>
                        @if ($mayManage)
                            <td>
                                @if ($shop->retiredAt === null)
                                    <div class="btn-list">
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.shops.rename', ['shopId' => $shop->id]) }}" data-mh-modal data-testid="renameShop">Rename</a>
                                        <x-confirm-action :id="'retire'.$loop->index" testid="retireShop" label="Retire" :title="'Retire '.$shop->name.'?'" confirm="Retire it" method="delete" small
                                                          :action="route('admin.shops.retire', ['shopId' => $shop->id])">
                                            <p class="mb-0">It stays on this list as retired. Retire or move its tools, areas and hardware first.</p>
                                        </x-confirm-action>
                                    </div>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.shops.index') : null" :next="$shops->nextCursor !== null ? route('admin.shops.index', ['cursor' => $shops->nextCursor]) : null" label="Pages of the shops" />
    </x-card>
</x-layouts.admin>
