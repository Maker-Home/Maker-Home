{{--
    The way back from a record to its list, and stepping to its neighbors there (docs/design.md ADM-1),
    drawn above the head of the record's page, the same for every list, and the page's one way back
    (`steps`, an App\Support\Admin\Lists\Steps). One small group of buttons: Back, an arrow and the word,
    then Previous and Next, each a chevron named for a screen reader with the neighbor's name; the place,
    as "12 of 143", stands beside the group. At either end the missing button is drawn disabled. A record
    no longer in the list says so in the place's stead. A page not opened from the list draws Back alone,
    to the list with nothing set. Every link is drawn by the server and carries the list's address, so
    stepping works with script off.
--}}
@props(['steps'])
<nav {{ $attributes->class(['mh-steps']) }} aria-label="{{ $steps->fromList ? 'Step through the list' : 'Back to the list' }}" data-testid="stepping">
    <span class="btn-group btn-group-sm" role="group">
        <a class="btn btn-outline-secondary" href="{{ $steps->back }}" data-testid="back"><x-icon name="arrow-left" />Back</a>
        @if ($steps->fromList)
            @if ($steps->previous !== null)
                <a class="btn btn-outline-secondary" href="{{ $steps->previous }}" rel="prev" title="Previous result" data-testid="previous"><x-icon name="chevron-left" /><span class="visually-hidden">Previous result: {{ $steps->previousName }}</span></a>
            @else
                <span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Previous result" data-testid="previous"><x-icon name="chevron-left" /><span class="visually-hidden">Previous result</span></span>
            @endif
            @if ($steps->next !== null)
                <a class="btn btn-outline-secondary" href="{{ $steps->next }}" rel="next" title="Next result" data-testid="next"><x-icon name="chevron-right" /><span class="visually-hidden">Next result: {{ $steps->nextName }}</span></a>
            @else
                <span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Next result" data-testid="next"><x-icon name="chevron-right" /><span class="visually-hidden">Next result</span></span>
            @endif
        @endif
    </span>
    @if ($steps->fromList && ! $steps->inList)
        <span class="mh-steps__place" data-testid="place">No longer in this list.</span>
    @elseif ($steps->fromList && $steps->place !== null)
        <span class="mh-steps__place" data-testid="place">{{ $steps->place }}</span>
    @endif
</nav>
