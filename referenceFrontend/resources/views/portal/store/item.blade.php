{{--
    One item of the member's Store (App\Http\Controllers\Portal\Store\ShowStoreItem), at the reading width,
    with a way back to the Store: $item's pictures, the one at $chosen (counted from nought) large with the
    item's name as its `alt`, and where it has more than one, each small under it as a link that chooses it,
    the one shown marked; its description and, for a numbered item, how many units are free. Then a button
    for each price with an amount set, in the API's order, each a link to the page that buys it
    (portal.store.prices); and for a donation whose giver chooses, the amount, how often, and Give, a form
    sent to App\Http\Controllers\Portal\Store\ShowGiveAmount, which comes back here with what was wrong.
    A numbered item with no unit free draws its waitlist ($waitlist, portal.store.waitlist) in place of
    the buttons. The buttons, or the waitlist, are the part ShowStoreItem::WAITLIST, which the waitlist's
    presses redraw in place (public/assets/parts.js), with the refusal of the last press at its top in the
    server's words ($waitlistRefusals), so one refused because a unit freed meanwhile shows the buttons. Works with script switched off.
--}}
@use('App\Http\Controllers\Portal\Store\ShowBuyItem')
@use('App\Http\Controllers\Portal\Store\ShowGiveAmount')
@use('App\Http\Controllers\Portal\Store\ShowStore')
@use('App\Http\Controllers\Portal\Store\ShowStoreItem')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Portal\StoreWords')
@php
    $shown = $item->pictures[$chosen] ?? null;
    $chosenTerms = StoreWords::chosenTerms($item);
    $amountFault = $faults->fieldFor(ShowStore::FORM, ShowBuyItem::AMOUNT);
    $termFault = $faults->fieldFor(ShowStore::FORM, ShowGiveAmount::TERM);
@endphp
<x-layouts.portal :title="$item->name" width="reading">
    <x-page-header :title="$item->name" :back="route('portal.store')" back-label="Store" />
    @include('admin.shared.done')
    @if ($faults->refusalFor(ShowStore::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowStore::FORM)" />
    @endif

    @if ($shown !== null)
        <div class="mh-item-pictures" data-testid="itemPictures">
            <img class="mh-item-pictures__shown" src="{{ route('store.picture', ['itemId' => $item->id, 'itemPictureId' => $shown->id]) }}" width="{{ $shown->width }}" height="{{ $shown->height }}" alt="{{ $item->name }}" data-testid="itemPictureShown">
            @if (count($item->pictures) > 1)
                <ul class="mh-item-pictures__others" aria-label="Pictures">
                    @foreach ($item->pictures as $picture)
                        <li>
                            <a @class(['mh-item-pictures__other', 'mh-item-pictures__other--shown' => $loop->index === $chosen]) href="{{ route('portal.store.item', ['itemId' => $item->id, ShowStoreItem::PICTURE => $loop->iteration]) }}"
                               @if ($loop->index === $chosen) aria-current="true" @endif data-testid="itemPictureChoice">
                                <img src="{{ route('store.picture', ['itemId' => $item->id, 'itemPictureId' => $picture->id]) }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="{{ $item->name }}, picture {{ $loop->iteration }}">
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <div class="mh-item-details" data-testid="storeItem">
        @if ($item->description !== null && $item->description !== '')
            <p class="mb-2" data-testid="storeDescription">{{ $item->description }}</p>
        @endif
        <div id="storeItemWaitlist" data-mh-part data-testid="storeBuying">
            @foreach ($waitlistRefusals as $refusal)
                <x-refusal :refusal="$refusal" />
            @endforeach
            @if ($waitlist !== null)
                @include('portal.store.waitlist', ['item' => $item, 'waitlist' => $waitlist])
            @else
                @if (ItemWords::freeUnits($item) !== null)
                    <p class="mb-2 text-secondary" data-testid="storeFree">{{ ItemWords::freeUnits($item) }}</p>
                @endif
                @include('portal.store.prices', ['item' => $item])
                @if ($chosenTerms !== [])
                    <form method="get" action="{{ route('portal.store.give', ['itemId' => $item->id]) }}" class="mt-3" data-testid="storeGiveForm">
                        <div class="mb-2">
                            <label class="form-label" for="amount-{{ $item->id }}">Amount</label>
                            <input @class(['form-control', 'is-invalid' => $amountFault !== null]) type="text" inputmode="decimal" id="amount-{{ $item->id }}" name="{{ ShowBuyItem::AMOUNT }}" required autocomplete="off"
                                   @if ($amountFault !== null) aria-invalid="true" aria-describedby="amount-{{ $item->id }}-error" @endif>
                            @if ($amountFault !== null)
                                <div class="invalid-feedback" id="amount-{{ $item->id }}-error">{{ $amountFault }}</div>
                            @endif
                        </div>
                        @if (count($chosenTerms) > 1)
                            <x-choices class="mb-2" :name="ShowGiveAmount::TERM" :id="'term-'.$item->id" label="How often" :choices="$chosenTerms" :value="array_key_first($chosenTerms)" />
                        @else
                            <input type="hidden" name="{{ ShowGiveAmount::TERM }}" value="{{ array_key_first($chosenTerms) }}">
                        @endif
                        @if ($termFault !== null)
                            <p class="text-danger small mb-2">{{ $termFault }}</p>
                        @endif
                        <button type="submit" class="btn btn-primary">Give</button>
                    </form>
                @endif
            @endif
        </div>
    </div>
</x-layouts.portal>
