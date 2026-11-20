{{--
    One figure tile, in <x-tiles>: what it counts, then the figure, and where there is one a second line
    (`note`), as one link to what it counts. The figure is what an operation answers, never one worked out
    by paging a list. `attention` marks a figure a person should act on, such as a queue with items
    waiting, in amber. A tile with no `href` leads nowhere and is drawn as a plain tile. The figure carries
    the test id `count`, the second line `note`; `testid` is the tile's own. `progress`, a part and its
    whole (`[value, max]`, both as the API gave them), draws a progress element under the second line,
    labeled by the tile's label for a screen reader, with the test id `progress`.
--}}
@props(['href' => null, 'label', 'figure', 'note' => null, 'attention' => false, 'testid' => null, 'progress' => null])
<li class="mh-tiles__item" @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    @if ($href !== null)
        <a {{ $attributes->class(['mh-tile', 'mh-tile--attention' => $attention]) }} href="{{ $href }}">
    @else
        <div {{ $attributes->class(['mh-tile', 'mh-tile--attention' => $attention]) }}>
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
