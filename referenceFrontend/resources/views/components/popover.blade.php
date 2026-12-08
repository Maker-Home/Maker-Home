{{--
    A popover: a small box of words and links that opens over the page from the thing it belongs to, as a
    calendar's day opens what is on that day. It is the browser's own popover (the attribute `popover`):
    one stands open at a time, Escape closes it and so does a press elsewhere. public/assets/popover.js
    opens it while the pointer rests on its host, the element marked data-mh-popover-host with its id,
    and keeps it open while the pointer is on the box; while the keyboard's focus is on a control of the
    host marked data-mh-popover-focus, and while the focus is inside the box; and from its button
    (<x-popover.button>) on a press, which is how a touch opens it. It is placed under its host, or over it
    where there is no room below, inside the screen. The box is drawn closed, and with script off it is
    never shown: what it holds is always on the page elsewhere, so nothing is lost.

    `id` names it, for its host and its button, and `label` is its name for a screen reader. The slot is
    what it holds.
--}}
@props(['id', 'label'])
<div {{ $attributes->class(['mh-popover']) }} id="{{ $id }}" popover role="group" aria-label="{{ $label }}" data-mh-popover>
    {{ $slot }}
</div>
