{{--
    A card: a title, what one operation answers (the slot), and where there is more, one link to all of it
    in the card's head. `id` names the title, which labels the card, so it is unique on the page. `flush`
    leaves out the body's padding, for a table or a list that runs to the card's edges. `level` is the
    title's heading level, 2 unless the card stands under another heading of the page's. `part` makes the
    card a part of its page that a press redraws in place (public/assets/parts.js): the card is drawn with
    that id and marked data-mh-part, and nothing more is drawn where none is given. `actions`, a slot, is
    what stands in the card's head beside its title: Add *thing*, which opens the form for a thing attached
    to the record in the modal (`docs/reference/frontend.md`, A record's page), drawn only where it holds something.
    `subtitle` is a line under the title, in the kit's muted words of a card's subtitle, drawn only where
    one is given: what the card holds in a few words, as how many directory syncs a program has.

    `plain` draws the card the public and the member's pages stand beside the calendar: the title inside
    the body with no rule under it, the slot (a sentence in it is drawn muted), and `actions`, a slot for
    a row of small buttons under it, drawn only where it holds something. The link to more stands beside
    the title. Classes: .mh-card--plain, .mh-card__head, .mh-card__title, .mh-card__actions.
--}}
@props(['title', 'id', 'href' => null, 'more' => 'See all', 'flush' => false, 'level' => 2, 'testid' => null, 'plain' => false, 'actions' => null, 'part' => null, 'subtitle' => null])
@php
    $heading = 'h'.max(2, min(4, (int) $level));
    $hasActions = $actions !== null && trim((string) $actions) !== '';
    $hasSubtitle = $subtitle !== null && trim((string) $subtitle) !== '';
@endphp
@if ($plain)
    <section {{ $attributes->class(['card', 'mh-card', 'mh-card--plain']) }} aria-labelledby="{{ $id }}"@if ($part !== null) id="{{ $part }}" data-mh-part @endif @if ($testid !== null) data-testid="{{ $testid }}" @endif>
        <div class="card-body">
            <div class="mh-card__head">
                <{{ $heading }} class="mh-card__title" id="{{ $id }}">{{ $title }}</{{ $heading }}>
                @if ($href !== null)
                    <a class="mh-card__more" href="{{ $href }}">{{ $more }}<x-icon name="chevron-right" /></a>
                @endif
            </div>
            @if ($hasSubtitle)
                <p class="card-subtitle">{{ $subtitle }}</p>
            @endif
            {{ $slot }}
            @if ($hasActions)
                <div class="mh-card__actions">{{ $actions }}</div>
            @endif
        </div>
    </section>
@else
    <section {{ $attributes->class(['card', 'mh-card']) }} aria-labelledby="{{ $id }}"@if ($part !== null) id="{{ $part }}" data-mh-part @endif @if ($testid !== null) data-testid="{{ $testid }}" @endif>
        <div class="card-header">
            @if ($hasSubtitle)
                <div>
                    <{{ $heading }} class="card-title" id="{{ $id }}">{{ $title }}</{{ $heading }}>
                    <p class="card-subtitle mb-0">{{ $subtitle }}</p>
                </div>
            @else
                <{{ $heading }} class="card-title" id="{{ $id }}">{{ $title }}</{{ $heading }}>
            @endif
            @if ($href !== null)
                <a class="mh-card__more" href="{{ $href }}">{{ $more }}<x-icon name="chevron-right" /></a>
            @endif
            @if ($hasActions)
                <div class="card-actions">{{ $actions }}</div>
            @endif
        </div>
        @if ($flush)
            {{ $slot }}
        @else
            <div class="card-body">{{ $slot }}</div>
        @endif
    </section>
@endif
