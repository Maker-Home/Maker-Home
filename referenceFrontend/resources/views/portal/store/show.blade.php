{{--
    The member's Store, laid out as a shop (App\Http\Controllers\Portal\Store\ShowStore): first, the
    card Offered to you (portal.store.offers, the part ShowStore::OFFERS), drawn only while a unit is
    offered to the person from a waitlist ($offers); then under the
    heading Items, $items, and under Donations, $donations, each a grid of tiles (<x-item-tile>), each a
    link to the item's page. A heading with nothing under it is not drawn, and with nothing offered at
    all the page says so in one line. A list the API refused says so in the grids' place ($itemsRefused).
    The tiles after the first row of the first grid fetch their picture lazily. Under the grids, the card Recurring
    (<x-feature::billing.recurring>), whose End and Stop act in place and redraw it (ShowStore::RECURRING). The sentence that
    says what was done, or a refusal, is at the top. Works with script switched off.
    Kept to an event or a course ($keptTo, its title or name, or '' where it could not be read; null for the
    whole Store; $keptToCourse where it is a course), the page
    draws a line that names it and a link back to the whole Store over the grids, and neither card. All of
    it is one part (ShowStore::BODY), which that link redraws in place.
--}}
@use('App\Http\Controllers\Portal\Store\ShowStore')
@php
    $shelves = array_filter(['Items' => ['entries' => $items, 'id' => 'itemsTitle', 'testid' => 'storeItems'],
                             'Donations' => ['entries' => $donations, 'id' => 'donationsTitle', 'testid' => 'storeDonations']],
                            static fn (array $shelf): bool => $shelf['entries'] !== []);
@endphp
<x-layouts.portal :title="ShowStore::TITLE">
    <x-page-header :title="ShowStore::TITLE" />
    @if ($faults->refusalFor(ShowStore::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowStore::FORM)" />
    @endif

    <div id="{{ ShowStore::BODY }}" data-mh-part>
    @if ($keptTo !== null)
        <p class="mb-3" data-testid="storeKeptTo">
            {{ $keptTo === '' ? ($keptToCourse ? 'These items go with this course.' : 'These items go with your class.') : 'These items go with '.$keptTo.'.' }}
            <a href="{{ route('portal.store') }}" data-mh-target="{{ ShowStore::BODY }}" data-testid="storeWhole">All of the Store</a>
        </p>
    @else
        @include('portal.store.offers', ['offers' => $offers])
    @endif

    @if ($itemsRefused !== null)
        <x-refusal :refusal="$itemsRefused" />
    @elseif ($shelves === [])
        <p class="text-secondary" data-testid="storeNone">Nothing is offered in the Store.</p>
    @else
        @foreach ($shelves as $title => $shelf)
            <section class="mh-shop" aria-labelledby="{{ $shelf['id'] }}" data-testid="{{ $shelf['testid'] }}">
                <h2 class="mh-shop__title" id="{{ $shelf['id'] }}">{{ $title }}</h2>
                <x-grid class="mh-shop__grid">
                    @foreach ($shelf['entries'] as $entry)
                        <x-item-tile :item="$entry" :href="route('portal.store.item', ['itemId' => $entry->id])" :lazy="! $loop->parent->first || $loop->index >= ShowStore::FIRST_ROW" />
                    @endforeach
                </x-grid>
            </section>
        @endforeach
    @endif

    @if ($keptTo === null)
        <x-feature::billing.recurring from="store" :target="\App\Http\Controllers\Portal\Store\ShowStore::RECURRING" />
    @endif
    </div>
</x-layouts.portal>
