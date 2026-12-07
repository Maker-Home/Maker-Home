{{--
    One figure tile, in <x-tiles>: what it counts, then the figure, and where there is one a second line
    (`note`), as one link to what it counts. The figure is what an operation answers, never one worked out
    by paging a list. `attention` marks a figure a person should act on, such as a task list with tasks
    waiting, in amber. A tile with no `href` leads nowhere and is drawn as a plain tile. The figure carries
    the test id `count`, the second line `note`; `testid` is the tile's own. `progress`, a part and its
    whole (`[value, max]`, both as the API gave them), draws a progress element under the second line,
    labeled by the tile's label for a screen reader, with the test id `progress`. `tone`, a case of
    App\Enums\Tone, colors the figure in that tone's one color, as `attention` colors it in amber, for a tile
    whose figure says where something stands, such as a unit's number on the units board. `muted` draws the
    tile faded, for a thing out of use; its words keep their contrast.
--}}
@props(['href' => null, 'label', 'figure', 'note' => null, 'attention' => false, 'testid' => null, 'progress' => null, 'tone' => null, 'muted' => false])
@php
    $classes = ['mh-tile', 'mh-tile--attention' => $attention, 'mh-tile--'.($tone?->value ?? '') => $tone instanceof \App\Enums\Tone, 'mh-tile--muted' => $muted];
@endphp
<li class="mh-tiles__item" @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    @if ($href !== null)
        <a {{ $attributes->class($classes) }} href="{{ $href }}">
    @else
        <div {{ $attributes->class($classes) }}>
    @endif
        <span class="mh-tile__label">{{ $label }}</span>
        <span class="mh-tile__figure" data-testid="count">{{ $figure }}</span>
        @if ($note !== null && $note !== '')
            <span class="small text-secondary" data-testid="note">{{ $note }}</span>
        @endif
        @if ($progress !== null)
            <progress class="progress progress-sm" value="{{ $progress[0] }}" max="{{ $progress[1] }}" aria-label="{{ $label }}" data-testid="progress">{{ $figure }}</progress>
        @endif
    @if ($href !== null)
        </a>
    @else
        </div>
    @endif
</li>
