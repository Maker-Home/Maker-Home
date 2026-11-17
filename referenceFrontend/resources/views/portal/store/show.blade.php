{{--
    The member's Store (App\Http\Controllers\Portal\Store\ShowStore): the card Recurring (<x-recurring>); then
    the cards Items and Donations, $items and $donations, each entry with its name, its description, how
    many units are free for a numbered one, and a button for each price with an amount set, which opens the
    page that buys it; for a donation whose giver chooses, the amount, how often, and Give, a form sent to
    App\Http\Controllers\Portal\Store\ShowGiveAmount. An entry with no free unit says so and offers no
    button. A list the API refused says so in its place ($itemsRefused). The sentence that says what was
    done, or a refusal, is at the top. Works with script switched off.
--}}
@use('App\Http\Controllers\Portal\Store\ShowBuyItem')
@use('App\Http\Controllers\Portal\Store\ShowGiveAmount')
@use('App\Http\Controllers\Portal\Store\ShowStore')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Portal\StoreWords')
<x-layouts.portal :title="ShowStore::TITLE">
    <x-page-header :title="ShowStore::TITLE" />
    @include('admin.shared.done')
    @if ($faults->refusalFor(ShowStore::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowStore::FORM)" />
    @endif

    <x-recurring from="store" />

    @foreach (['Items' => ['entries' => $items, 'id' => 'itemsTitle', 'testid' => 'storeItems', 'none' => 'No items are offered.'],
               'Donations' => ['entries' => $donations, 'id' => 'donationsTitle', 'testid' => 'storeDonations', 'none' => 'No donations are offered.']] as $title => $card)
        <x-card :title="$title" :id="$card['id']" :testid="$card['testid']">
            @if ($itemsRefused !== null)
                <x-refusal :refusal="$itemsRefused" />
            @elseif ($card['entries'] === [])
                <p class="mb-0 text-secondary" data-testid="storeNone">{{ $card['none'] }}</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($card['entries'] as $entry)
                        <li class="mb-4" data-testid="storeEntry">
                            <h3 class="h4 mb-1">{{ $entry->name }}</h3>
                            @if ($entry->description !== null && $entry->description !== '')
                                <p class="mb-1" data-testid="storeDescription">{{ $entry->description }}</p>
                            @endif
                            @if (ItemWords::freeUnits($entry) !== null)
                                <p class="mb-1 text-secondary" data-testid="storeFree">{{ ItemWords::freeUnits($entry) }}</p>
                            @endif
                            @if (ItemWords::noneFree($entry))
                                <p class="mb-0" data-testid="storeNoneFree">{{ StoreWords::NONE_FREE }}</p>
                            @else
                                @if (StoreWords::setPrices($entry) !== [])
                                    <div class="d-flex flex-wrap gap-2">
                                        @foreach (StoreWords::setPrices($entry) as $price)
                                            <a class="btn btn-outline-primary" href="{{ route('portal.store.buy', ['itemId' => $entry->id, 'itemPriceId' => $price->id]) }}" data-testid="storeBuy">{{ StoreWords::button($entry, $price) }}</a>
                                        @endforeach
                                    </div>
                                @endif
                                @php($chosenTerms = StoreWords::chosenTerms($entry))
                                @if ($chosenTerms !== [])
                                    <form method="get" action="{{ route('portal.store.give', ['itemId' => $entry->id]) }}" class="mt-2 col-sm-8 col-md-6 col-lg-4" data-testid="storeGiveForm">
                                        <div class="mb-2">
                                            <label class="form-label" for="amount-{{ $entry->id }}">Amount</label>
                                            <input class="form-control" type="text" inputmode="decimal" id="amount-{{ $entry->id }}" name="{{ ShowBuyItem::AMOUNT }}" required autocomplete="off">
                                        </div>
                                        @if (count($chosenTerms) > 1)
                                            <x-choices class="mb-2" :name="ShowGiveAmount::TERM" :id="'term-'.$entry->id" label="How often" :choices="$chosenTerms" :value="array_key_first($chosenTerms)" />
                                        @else
                                            <input type="hidden" name="{{ ShowGiveAmount::TERM }}" value="{{ array_key_first($chosenTerms) }}">
                                        @endif
                                        <button type="submit" class="btn btn-primary">Give</button>
                                    </form>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    @endforeach
</x-layouts.portal>
