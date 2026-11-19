{{--
    A button for each price of $item with an amount set, in the API's order, each a link to the page that
    buys it at that price (App\Http\Controllers\Portal\Store\ShowBuyItem), with its words
    (App\Support\Portal\StoreWords::button). Nothing where no price has an amount set. Drawn on the item's
    page (portal.store.item), and by its waitlist for a unit offered (portal.store.waitlist).
--}}
@use('App\Support\Portal\StoreWords')
@if (StoreWords::setPrices($item) !== [])
    <div class="d-flex flex-wrap gap-2">
        @foreach (StoreWords::setPrices($item) as $price)
            <a class="btn btn-primary" href="{{ route('portal.store.buy', ['itemId' => $item->id, 'itemPriceId' => $price->id]) }}" data-testid="storeBuy">{{ StoreWords::button($item, $price) }}</a>
        @endforeach
    </div>
@endif
