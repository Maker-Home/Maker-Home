{{--
    Stepping from a record to its neighbors in the list it was opened from (docs/design.md ADM-1), drawn
    in the header of the record's page, the same for every list: Back to the list, Previous, the place as
    "12 of 143", and Next (`steps`, an App\Support\Admin\Lists\Steps). At either end the missing link is
    greyed words. With no place, Previous and Next stand alone. A record no longer in the list says so in
    the place's stead. Every link is drawn by the server and carries the list's address, so stepping works
    with script off.
--}}
@props(['steps'])
<nav {{ $attributes->class(['mh-steps']) }} aria-label="Step through the list" data-testid="stepping">
    <a class="mh-steps__back" href="{{ $steps->back }}" data-testid="backToList"><x-icon name="chevron-left" />Back to the list</a>
    <span class="mh-steps__links">
        @if ($steps->previous !== null)
            <a class="btn btn-outline-secondary btn-sm" href="{{ $steps->previous }}" rel="prev" data-testid="previous">Previous<span class="visually-hidden">: {{ $steps->previousName }}</span></a>
        @else
            <span class="btn btn-outline-secondary btn-sm disabled" aria-disabled="true" data-testid="previous">Previous</span>
        @endif
        @if (! $steps->inList)
            <span class="mh-steps__place" data-testid="place">No longer in this list.</span>
        @elseif ($steps->place !== null)
            <span class="mh-steps__place" data-testid="place">{{ $steps->place }}</span>
        @endif
        @if ($steps->next !== null)
            <a class="btn btn-outline-secondary btn-sm" href="{{ $steps->next }}" rel="next" data-testid="next">Next<span class="visually-hidden">: {{ $steps->nextName }}</span></a>
        @else
            <span class="btn btn-outline-secondary btn-sm disabled" aria-disabled="true" data-testid="next">Next</span>
        @endif
    </span>
</nav>
