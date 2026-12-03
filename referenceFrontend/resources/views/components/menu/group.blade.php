{{--
    A group of a menu: a <details> element whose heading is its <summary>, so it opens and closes with
    script off. The layout writes `open` on the group that holds the page shown. Down the side it opens
    in place; along the top it opens as a small list under its heading, which assets/menu.js closes on
    Escape or a press elsewhere. One group of a menu is open at a time: opening one closes the other,
    which the same script does. Its entries are <x-menu.entry>.
--}}
@props(['label', 'open' => false])
<details {{ $attributes->class(['mh-menu__group']) }} @if ($open) open @endif>
    <summary>
        <span class="mh-menu__heading">{{ $label }}</span>
        <x-icon name="chevron-down" />
    </summary>
    <div class="mh-menu__list">
        {{ $slot }}
    </div>
</details>
