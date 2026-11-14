{{--
    A card: a title, what one operation answers (the slot), and where there is more, one link to all of it
    in the card's head. `id` names the title, which labels the card, so it is unique on the page. `flush`
    leaves out the body's padding, for a table or a list that runs to the card's edges. `level` is the
    title's heading level, 2 unless the card stands under another heading of the page's.
--}}
@props(['title', 'id', 'href' => null, 'more' => 'See all', 'flush' => false, 'level' => 2, 'testid' => null])
@php
    $heading = 'h'.max(2, min(4, (int) $level));
@endphp
<section {{ $attributes->class(['card', 'mh-card']) }} aria-labelledby="{{ $id }}" @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    <div class="card-header">
        <{{ $heading }} class="card-title" id="{{ $id }}">{{ $title }}</{{ $heading }}>
        @if ($href !== null)
            <a class="mh-card__more" href="{{ $href }}">{{ $more }}<x-icon name="chevron-right" /></a>
        @endif
    </div>
    @if ($flush)
        {{ $slot }}
    @else
        <div class="card-body">{{ $slot }}</div>
    @endif
</section>
