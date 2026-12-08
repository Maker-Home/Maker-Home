{{--
    Filters that are links: each chip adds or drops one word of the address, so there is nothing to press
    and nothing to submit. The chosen ones are filled and marked aria-current="true". `chips` is a list of
    each chip's `label`, `href` and `current`. On a phone the row scrolls sideways inside itself.

    `oneRow` keeps the row to one line at any width: as many chips as fit stand on it, in the order given,
    and the rest wait behind a last button, More, which shows them in place on the lines under it and then
    reads Less (public/assets/chips.js, the disclosure pattern: the button's aria-expanded says which).
    A chosen chip always stands on the line, in its place, and others make room for it. Such a row wraps
    and never scrolls, and on a phone its chips are smaller. With script off every chip is shown and More
    is not drawn.

    A chip leads back to its own page, so it redraws in place (public/assets/parts.js): `target` names the
    parts of the page a chip's link redraws, written on each link as data-mh-target, and the address and
    the history follow, as a list's pager does. Every use gives it the list's part and a part that holds
    the chips, so the chip pressed is the one shown chosen: a part around them, or the row itself, given
    an `id` and data-mh-part. With script off, or where the page draws none of the parts, a chip is a
    plain link.
--}}
@props(['label', 'chips', 'target', 'oneRow' => false])
<nav {{ $attributes->class(['mh-chips', 'mh-chips--one-row' => $oneRow]) }} aria-label="{{ $label }}"@if ($oneRow) data-mh-chips-row @endif>
    @foreach ($chips as $chip)
        <a class="mh-chip" href="{{ $chip['href'] }}" data-mh-target="{{ $target }}" @if ($chip['current']) aria-current="true" @endif>{{ $chip['label'] }}</a>
    @endforeach
    @if ($oneRow)
        <button type="button" class="mh-chip mh-chips__more" aria-expanded="false" hidden data-mh-chips-more>More</button>
    @endif
</nav>
