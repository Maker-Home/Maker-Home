{{--
    The button that opens and closes a popover (<x-popover>) on a press, which is how a touch opens it: the
    browser's own popover button (`popovertarget`), which says to a screen reader whether the box is open.
    It is drawn hidden and shown by public/assets/popover.js, so with script off no button is drawn that
    does nothing. A press on it while the box stands open from the pointer resting on its host keeps the
    box open. `for` is the popover's id, `label` the button's name for a screen reader, which holds the
    words the slot shows, and the slot is what it shows: small, a count or a mark.
--}}
@props(['for', 'label'])
<button type="button" {{ $attributes->class(['mh-popover__button']) }} popovertarget="{{ $for }}" aria-label="{{ $label }}" hidden data-mh-popover-button>{{ $slot }}</button>
