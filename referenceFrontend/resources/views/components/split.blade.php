{{--
    A detail page's two columns: the main one (the slot), a column of cards, and the side one (`side`),
    which holds the summary. The summary comes first in the page, so it is read first and stands on top on
    a narrow screen; from 80rem it stands to the right of the main column and stays in view. A side that
    may be taller than the screen, such as a form to register, gives `sticky` false: it then scrolls with
    the page, so its foot is never out of reach.
--}}
@props(['side' => null, 'sticky' => true])
<div {{ $attributes->class(['mh-split', 'mh-split--scrolls' => ! $sticky]) }}>
    @if ($side !== null && trim((string) $side) !== '')
        <div class="mh-split__side">{{ $side }}</div>
    @endif
    <div class="mh-split__main">{{ $slot }}</div>
</div>
