{{--
    One menu, for every area (docs/design.md section 13, POR-1): down the side of a wide screen for the
    admin pages (`side`), along the top for the public and member pages (`top`). Its entries are
    <x-menu.entry>, alone or in an <x-menu.group>, which the layout draws from what the API offers the
    person; this draws no entry of its own.

    On a phone the menu is hidden, and the header's menu button is a link to the menu's own id: the
    stylesheet shows the menu whose id is the address's target as a sheet under the header, so it opens
    and closes with script off. `before` is drawn first in the sheet and only there: the switch between
    the member's and the admin pages, which a wide screen shows in the header.

    `testid` is the area's test id (adminNavigation, portalNavigation, publicNavigation), on the element
    that holds the menu. `id` is "menu" for a page's own menu, which the header's button names; another
    id only for a sample on the component page.
--}}
@props(['variant' => 'top', 'label', 'id' => 'menu', 'testid' => null, 'before' => null])
@php
    if (! in_array($variant, ['top', 'side'], true)) {
        throw new InvalidArgumentException('A menu stands along the top or down the side, not '.$variant.'.');
    }
@endphp
<nav {{ $attributes->class(['mh-menu', 'mh-menu--'.$variant]) }} id="{{ $id }}" @if ($testid !== null) data-testid="{{ $testid }}" @endif aria-label="{{ $label }}">
    @if ($before !== null && trim((string) $before) !== '')
        <div class="mh-menu__before">{{ $before }}</div>
    @endif
    {{ $slot }}
</nav>
