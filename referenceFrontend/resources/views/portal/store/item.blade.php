{{--
    One item of the member's Store (SVC-1, SVC-10, POR-20), at the reading width, with a way back to the Store:
    $item's pictures, the one at $chosen (counted from nought) large and the others as links that choose it;
    then the buttons of its prices (portal.store.prices), or for a donation whose giver chooses, the amount,
    how often and Give, a form sent to App\Http\Controllers\Portal\Store\ShowGiveAmount, which comes back
    here with what was wrong ($faults). A numbered item with no unit free draws its waitlist ($waitlist,
    portal.store.waitlist) in place of the buttons; the buttons or the waitlist are the part
    ShowStoreItem::WAITLIST, redrawn in place, with $waitlistRefusals, the refusal of the last press, at its
    top. Works with script switched off.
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
    @if ($faults->refusalFor(ShowStore::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowStore::FORM)" />
    @endif

    @if ($shown !== null)
        <div class="mh-item-pictures" data-testid="itemPictures">
            <x-picture class="mh-item-pictures__shown" :picture="$shown" public :alt="$item->name" testid="itemPictureShown" />
            @if (count($item->pictures) > 1)
                <ul class="mh-item-pictures__others" aria-label="Pictures">
                    @foreach ($item->pictures as $picture)
                        <li>
                            <a @class(['mh-item-pictures__other', 'mh-item-pictures__other--shown' => $loop->index === $chosen]) href="{{ route('portal.store.item', ['itemId' => $item->id, ShowStoreItem::PICTURE => $loop->iteration]) }}"
                               @if ($loop->index === $chosen) aria-current="true" @endif data-testid="itemPictureChoice">
                                <x-picture :picture="$picture" public :alt="$item->name.', picture '.$loop->iteration" />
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
                        <x-field :field="ShowBuyItem::AMOUNT" :id="'amount-'.$item->id" label="Amount" width="short" inputmode="decimal" required autocomplete="off" :error="$amountFault" />
                        @if (count($chosenTerms) > 1)
                            <x-choices class="mb-2" :name="ShowGiveAmount::TERM" :id="'term-'.$item->id" label="How often" :choices="$chosenTerms" :value="array_key_first($chosenTerms)" />
                        @else
                            <input type="hidden" name="{{ ShowGiveAmount::TERM }}" value="{{ array_key_first($chosenTerms) }}">
                        @endif
                        @if ($termFault !== null)
                            <p class="text-danger small mb-2">{{ $termFault }}</p>
                        @endif
                        <x-button variant="primary">Give</x-button>
                    </form>
                @endif
            @endif
        </div>
    </div>
</x-layouts.portal>
