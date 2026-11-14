{{--
    A detail page's two columns: the main one (the slot), a column of cards, and the side one (`side`),
    which holds the summary. The summary comes first in the page, so it is read first and stands on top on
    a narrow screen; from 80rem it stands to the right of the main column and stays in view.
--}}
@props(['side' => null])
<div {{ $attributes->class(['mh-split']) }}>
    @if ($side !== null && trim((string) $side) !== '')
        <div class="mh-split__side">{{ $side }}</div>
    @endif
    <div class="mh-split__main">{{ $slot }}</div>
</div>
