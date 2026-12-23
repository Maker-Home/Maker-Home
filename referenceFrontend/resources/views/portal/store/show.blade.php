{{--
    The member's Store, laid out as a shop (SVC-1, SVC-10, SVC-13, POR-20): the card Offered to you
    (portal.store.offers, the part ShowStore::OFFERS), drawn only while a unit is offered to the person
    ($offers); under Items, $items, and under Donations, $donations, each a grid of tiles (<x-item-tile>), a
    heading with nothing under it not drawn, and with nothing offered one line that says so; $itemsRefused in
    the grids' place where the list was refused; then the card Recurring (<x-feature::billing.recurring>),
    redrawn in place by End and Stop (ShowStore::RECURRING). $faults is what the last form left, drawn at the
    top. Kept to a program ($keptTo, its name, '' where it could not be read, null for the whole Store), the
    page draws a line that names it and a link back to the whole Store, and neither card; everything is the
    part ShowStore::BODY, which that link redraws. Works with script switched off.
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
            {{ $keptTo === '' ? 'These items go with this program.' : 'These items go with '.$keptTo.'.' }}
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
