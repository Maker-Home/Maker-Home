{{--
    Filters that are links: each chip adds or drops one word of the address, so there is nothing to press
    and nothing to submit. The chosen ones are filled and marked aria-current="true". `chips` is a list of
    each chip's `label`, `href` and `current`. On a phone the row scrolls sideways inside itself.
--}}
@props(['label', 'chips'])
<nav {{ $attributes->class(['mh-chips']) }} aria-label="{{ $label }}">
    @foreach ($chips as $chip)
        <a class="mh-chip" href="{{ $chip['href'] }}" @if ($chip['current']) aria-current="true" @endif>{{ $chip['label'] }}</a>
    @endforeach
</nav>
