{{--
    A row of figure tiles (<x-tile>), as a list, in columns that add themselves at the narrowest a tile
    may get (--mh-tile-min). `label` says what the tiles are, for a screen reader. `compact` draws them
    smaller, many to a row, for tiles that are each one small thing, such as the units of an item.
--}}
@props(['label', 'compact' => false])
<ul {{ $attributes->class(['mh-tiles', 'mh-tiles--compact' => $compact]) }} aria-label="{{ $label }}">
    {{ $slot }}
</ul>
