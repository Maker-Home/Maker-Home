{{--
    A row of figure tiles (<x-tile>), as a list, in columns that add themselves at the narrowest a tile
    may get (--mh-tile-min). `label` says what the tiles are, for a screen reader.
--}}
@props(['label'])
<ul {{ $attributes->class(['mh-tiles']) }} aria-label="{{ $label }}">
    {{ $slot }}
</ul>
