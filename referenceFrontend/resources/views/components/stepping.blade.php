{{--
    The way back from a record to its list, and stepping to its neighbors there (docs/design.md ADM-1),
    drawn above the head of the record's page, the same for every list, and the page's one way back
    (`steps`, an App\Support\Admin\Lists\Steps). One small group of buttons: Back, an arrow and the word,
    then Previous and Next, each a chevron named for a screen reader with the neighbor's name; the place,
    as "12 of 143", stands beside the group. At either end the missing button is drawn disabled. A record
    no longer in the list says so in the place's stead. A page not opened from the list draws Back alone,
    to the list with nothing set, or to where the page leads back to. Where Back leads (`backTo`, as "Back
    to Programs") is said to a screen reader, as the name of a group of Back alone, and is Back's hover
    text; the word drawn stays Back. Every link is drawn by the server and carries the list's address, so
    stepping works with script off. Below the kit's small breakpoint Back is its arrow alone, its word kept
    for a screen reader, and the group and the place stay on one line.
--}}
@props(['steps'])
@php($backWords = 'Back to '.$steps->backTo)
<nav {{ $attributes->class(['mh-steps']) }} aria-label="{{ $steps->fromList ? 'Step through the list' : $backWords }}" data-testid="stepping">
    <span class="btn-group btn-group-sm" role="group">
        <x-button :href="$steps->back" icon="arrow-left" :title="$backWords" testid="back"><span class="mh-steps__word">Back</span></x-button>
        @if ($steps->fromList)
            @if ($steps->previous !== null)
                <x-button :href="$steps->previous" icon="chevron-left" :of="'Previous result: '.$steps->previousName" testid="previous" rel="prev" title="Previous result"></x-button>
            @else
                <span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Previous result" data-testid="previous"><x-icon name="chevron-left" /><span class="visually-hidden">Previous result</span></span>
            @endif
            @if ($steps->next !== null)
                <x-button :href="$steps->next" icon="chevron-right" :of="'Next result: '.$steps->nextName" testid="next" rel="next" title="Next result"></x-button>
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
