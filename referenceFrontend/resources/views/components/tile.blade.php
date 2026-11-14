{{--
    One figure tile, in <x-tiles>: what it counts, then the figure, as one link to what it counts. The
    figure is what an operation answers, never one worked out by paging a list. `attention` marks a figure
    a person should act on, such as a queue with items waiting, in amber. The figure carries the test id
    `count`; `testid` is the tile's own.
--}}
@props(['href', 'label', 'figure', 'attention' => false, 'testid' => null])
<li class="mh-tiles__item" @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    <a {{ $attributes->class(['mh-tile', 'mh-tile--attention' => $attention]) }} href="{{ $href }}">
        <span class="mh-tile__label">{{ $label }}</span>
        <span class="mh-tile__figure" data-testid="count">{{ $figure }}</span>
    </a>
</li>
