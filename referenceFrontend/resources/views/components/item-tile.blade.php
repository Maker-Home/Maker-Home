{{--
    One item of the Store as a shop shows it, in <x-grid>: its first picture at four to three, cropped by
    the browser, or a plain placeholder with the kit's icon where it has none; its name; one line of price
    (StoreWords::priceLine); and for an item with numbered units how many are free, or Sold out. The whole
    tile is one link (`href`), to the item's page. The picture's `alt` is empty, since the name beside it
    says what it is, and it carries its own width and height; `lazy` marks one beyond the first row, which
    the browser fetches as it nears it. `testid` is the tile's own. The picture is drawn by <x-picture> at
    its public address, since every item's picture is public; `pictureAddress` stands in for that address
    only on the kit's component page, whose sample items have no picture at the API.
--}}
@use('App\Support\Admin\ItemWords')
@use('App\Support\Portal\StoreWords')
@props(['item', 'href', 'lazy' => false, 'testid' => 'itemTile', 'pictureAddress' => null])
@php($picture = StoreWords::firstPicture($item))
<a {{ $attributes->class(['mh-item-tile']) }} href="{{ $href }}" data-testid="{{ $testid }}">
    <span class="mh-item-tile__picture">
        <x-picture :picture="$picture" public :lazy="$lazy" :src="$pictureAddress" testid="tilePicture" icon="inbox" tile-class="mh-item-tile__placeholder" tile-testid="tileNoPicture" />
    </span>
    <span class="mh-item-tile__name" data-testid="tileName">{{ $item->name }}</span>
    <span class="mh-item-tile__price" data-testid="tilePrice">{{ StoreWords::priceLine($item) }}</span>
    @if (ItemWords::noneFree($item))
        <span class="mh-item-tile__units mh-item-tile__units--none" data-testid="tileUnits">{{ StoreWords::SOLD_OUT }}</span>
    @elseif (ItemWords::freeUnits($item) !== null)
        <span class="mh-item-tile__units" data-testid="tileUnits">{{ ItemWords::freeUnits($item) }}</span>
    @endif
</a>
