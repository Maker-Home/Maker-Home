{{--
    A page about one program as one box, the member's page of a program and the kit's approved sketches of a
    panel, which public/assets/modal.js shows over the page that opened it (a session's own page is no panel): it writes the one element marked data-mh-modal-body, with the title's words
    and the title's id that the script reads, so a link marked data-mh-modal opens it in the dialog. Opened
    by its own address, with script off too, it is the same box at the top of the page.

    In order: a round close link to `back`, marked data-mh-modal-close, which a screen reader names Close;
    the page's notice (<x-notices>), which the page shell then does not draw;
    the top, with the first mark (`mark`, in the colour `tone`, an App\Enums\CalendarTone), any further
    marks (`marks`, a slot), the title (`title`, a heading of `level`, 1 on the session's own page), the
    text (the slot), the facts (`facts`, a slot for <x-facts>), one sentence of notice (`notice`, a slot),
    and, where `jumpTo` names the id of the member's side, the link "I am a member: sign in" that jumps
    down to it, drawn only while the sides stand one above the other; then the sides (`sides`, a slot
    for <x-feature::sessions.register :jump="false">, or one sentence in a <p> in place of them); then the closing line
    (`foot`, a slot), drawn only where it holds something. Every word is what the page passes, from what
    the API answers.

    The dialog takes its width from what it holds, by the stylesheet alone: 58rem with two sides, 34rem
    with one or none. Below 36rem it fills the screen, and the whole panel scrolls as one. `id` names the
    box and starts the ids under it (the title is `{id}Title`); `testid` names it for the tests, and its
    parts `{testid}Close`, `{testid}Notice`, `{testid}Jump` and `{testid}Foot`.

    Classes: .mh-session-panel, .mh-modal__close, .mh-modal__event, .mh-modal__marks, .mh-modal__heading,
    .mh-modal__text, .mh-modal__notice, .mh-modal__jump, .mh-modal__sides, .mh-modal__foot.
--}}
@props(['title', 'back', 'mark' => null, 'tone' => null, 'jumpTo' => null, 'level' => 1, 'id' => 'eventPanel', 'testid' => 'eventPanel', 'marks' => null, 'facts' => null, 'notice' => null, 'sides' => null, 'foot' => null])
@php
    $tone = $tone instanceof \App\Enums\CalendarTone ? $tone : \App\Enums\CalendarTone::Teaching;
    $heading = 'h'.max(1, min(4, (int) $level));
    $filled = static fn (mixed $part): bool => $part !== null && trim((string) $part) !== '';
    $hasMark = $mark !== null && $mark !== '';
@endphp
<section {{ $attributes->class(['mh-session-panel']) }} id="{{ $id }}" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="{{ $id }}Title" aria-labelledby="{{ $id }}Title" data-testid="{{ $testid }}">
    <a class="mh-modal__close" href="{{ $back }}" data-mh-modal-close aria-label="Close" data-testid="{{ $testid }}Close"><x-icon name="x" /></a>
    <x-notices />
    <div class="mh-modal__event">
        @if ($hasMark || $filled($marks))
            <p class="mh-modal__marks">
                @if ($hasMark)
                    <span class="{{ $tone->classes() }}">{{ $mark }}</span>
                @endif
                {{ $marks }}
            </p>
        @endif
        <{{ $heading }} class="mh-modal__heading" id="{{ $id }}Title">{{ $title }}</{{ $heading }}>
        @if ($filled($slot))
            <div class="mh-modal__text">{{ $slot }}</div>
        @endif
        {{ $facts }}
        @if ($filled($notice))
            <p class="mh-modal__notice" data-testid="{{ $testid }}Notice">{{ $notice }}</p>
        @endif
        @if ($jumpTo !== null && $jumpTo !== '')
            <a class="mh-modal__jump" href="#{{ $jumpTo }}" data-testid="{{ $testid }}Jump">I am a member: sign in</a>
        @endif
    </div>
    @if ($filled($sides))
        <div class="mh-modal__sides">{{ $sides }}</div>
    @endif
    @if ($filled($foot))
        <div class="mh-modal__foot" data-testid="{{ $testid }}Foot">{{ $foot }}</div>
    @endif
</section>
