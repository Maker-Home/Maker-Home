{{--
    One section of a record's page, the panel of one tab of the head (<x-record-head>), which shows it alone
    (public/assets/recordHead.js, which hides the others and gives the open one role tabpanel, labelled by
    its tab; with script off every section stands on the page and the tab jumps to it): its heading,
    `title`, the tab's words, an h2 with the id `id` and "Title" after it, and its cards under it. The cards
    of the slot stand in one column and those of `side` in a second beside it on a wide screen, the main
    column two parts of the width and the side one, each column stacking on its own so a short card leaves
    no hole beside a long one; below the kit's large breakpoint the two are one column. Without `side` the slot takes the whole width, as it does where `side` holds only a part (data-mh-part) that draws nothing yet, which a press may draw in place later. Where the section is one card
    of its own name, `card` draws that card with the section's heading as the card's, and no second
    heading; `flush` then leaves out the card body's padding, for a list or a table that runs to the card's
    edges, as <x-card flush> does. `testid` names it for the tests. `reviewed` marks a section of fields whose change is saved
    through a review, a step of the save that shows what the change would do (a certification's
    permissions): where it holds a change, or the head is drawn back from a refusal, the head's Save sends the
    form as a page and not in place, so its answer, the review, is drawn whole (public/assets/recordHead.js).

    Where the first card of its slot has the section's title, the card is the landmark of that name and the
    section is given no name of its own, so the page holds no two landmarks named alike; with script on the
    open section is named by its tab. The section's heading is then not drawn either: the card's title
    stands, so the tab's words are not said twice over one card, and it is drawn at the section's own level,
    h2, whatever level the card was given, so the page's headings skip no level.
--}}
@props(['id', 'title', 'side' => null, 'card' => false, 'flush' => false, 'testid' => null, 'reviewed' => false])
@php
    $cardTitled = ! $card && preg_match('~<h([2-4]) class="(?:card-title|mh-card__title)" id="([^"]+)">(.*?)</h\1>~s', (string) $slot, $first) === 1
        && trim(html_entity_decode(strip_tags($first[3]), ENT_QUOTES | ENT_HTML5)) === (string) $title;
    $column = $cardTitled && $first[1] !== '2'
        ? new \Illuminate\Support\HtmlString(preg_replace('~<h'.$first[1].'( class="(?:card-title|mh-card__title)" id="'.preg_quote($first[2], '~').'">.*?)</h'.$first[1].'>~s', '<h2$1</h2>', (string) $slot, 1))
        : $slot;
@endphp
<section {{ $attributes->class(['mh-record-section']) }} id="{{ $id }}"@unless ($cardTitled) aria-labelledby="{{ $id }}Title"@endunless data-mh-record-section @if ($reviewed) data-mh-record-review @endif @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    @if ($card)
        <div class="card mh-card">
            <div class="card-header">
                <h2 class="card-title" id="{{ $id }}Title">{{ $title }}</h2>
            </div>
            @if ($flush)
                {{ $slot }}
            @else
                <div class="card-body">{{ $slot }}</div>
            @endif
        </div>
    @else
        @unless ($cardTitled)
            <h2 class="mh-record-section__title" id="{{ $id }}Title">{{ $title }}</h2>
        @endunless
        @php($hasSide = $side !== null && trim((string) $side) !== '')
        <div @class(['mh-record-section__cards', 'mh-record-section__cards--two' => $hasSide])>
            <div class="mh-record-section__column">{{ $column }}</div>
            @if ($hasSide)
                <div class="mh-record-section__column">{{ $side }}</div>
            @endif
        </div>
    @endif
</section>
