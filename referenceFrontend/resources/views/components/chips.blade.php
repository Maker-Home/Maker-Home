{{--
    Filters that are links: each chip adds or drops one word of the address, so there is nothing to press
    and nothing to submit. The chosen ones are filled and marked aria-current="true". `chips` is a list of
    each chip's `label`, `href` and `current`. On a phone the row scrolls sideways inside itself.

    A chip leads back to its own page, so it redraws in place (public/assets/parts.js): `target` names the
    parts of the page a chip's link redraws, written on each link as data-mh-target, and the address and
    the history follow, as a list's pager does. Every use gives it the list's part and a part that holds
    the chips, so the chip pressed is the one shown chosen: a part around them, or the row itself, given
    an `id` and data-mh-part. With script off, or where the page draws none of the parts, a chip is a
    plain link.
--}}
@props(['label', 'chips', 'target'])
<nav {{ $attributes->class(['mh-chips']) }} aria-label="{{ $label }}">
    @foreach ($chips as $chip)
        <a class="mh-chip" href="{{ $chip['href'] }}" data-mh-target="{{ $target }}" @if ($chip['current']) aria-current="true" @endif>{{ $chip['label'] }}</a>
    @endforeach
</nav>
