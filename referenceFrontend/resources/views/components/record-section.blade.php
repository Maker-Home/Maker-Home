{{--
    One section of a record's page that is its form, which a link of the head leads to (<x-record-head>):
    its heading, `title`, an h2 with the id `id` and "Title" after it, and its cards under it. The cards of
    the slot stand in one column and those of `side` in a second beside it on a wide screen, each column
    stacking on its own so a short card leaves no hole beside a long one; below the kit's large breakpoint
    the two are one column. Without `side` the slot takes the whole width. Where the section is one card
    of its own name, `card` draws that card with the section's heading as the card's, and no second
    heading. `testid` names it for the tests.
--}}
@props(['id', 'title', 'side' => null, 'card' => false, 'testid' => null])
<section {{ $attributes->class(['mh-record-section']) }} id="{{ $id }}" aria-labelledby="{{ $id }}Title" data-mh-record-section @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    @if ($card)
        <div class="card mh-card">
            <div class="card-header">
                <h2 class="card-title" id="{{ $id }}Title">{{ $title }}</h2>
            </div>
            <div class="card-body">{{ $slot }}</div>
        </div>
    @else
        <h2 class="mh-record-section__title" id="{{ $id }}Title">{{ $title }}</h2>
        @php($hasSide = $side !== null && trim((string) $side) !== '')
        <div @class(['mh-record-section__cards', 'mh-record-section__cards--two' => $hasSide])>
            <div class="mh-record-section__column">{{ $slot }}</div>
            @if ($hasSide)
                <div class="mh-record-section__column">{{ $side }}</div>
            @endif
        </div>
    @endif
</section>
