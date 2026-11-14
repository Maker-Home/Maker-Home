{{--
    What a card, a list or the calendar says when there is nothing: one sentence (the slot), and where
    there is one, the one thing to do (`action`, a link or a button). Inside a card it has no frame of
    its own. `icon` is an icon of resources/icons.
--}}
@props(['icon' => 'inbox', 'action' => null, 'testid' => 'empty'])
<div {{ $attributes->class(['mh-empty']) }} data-testid="{{ $testid }}">
    <x-icon :name="$icon" />
    <p class="mh-empty__text">{{ $slot }}</p>
    @if ($action !== null && trim((string) $action) !== '')
        <div class="mh-empty__action">{{ $action }}</div>
    @endif
</div>
