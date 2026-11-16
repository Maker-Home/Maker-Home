{{--
    The switch between a person's member pages and the admin pages: two words in one pill, "Public" and
    "Admin", each a plain link, the side the person is on filled and marked aria-current="true". The layout draws it only for a
    person who has anything in the admin area, as the API answers (the read of who is calling holds at
    least one permission); a member with no role never sees it (POR-16). It stands in the header on a wide
    screen and first in the menu's sheet on a phone, so a layout draws it in both places, the second with
    the test id `areaSwitchInMenu`: at any width one of the two is hidden. `label` is its name for a screen
    reader, another only for a sample on the component page, which shows two at once.
--}}
@props(['area', 'memberHref' => null, 'adminHref' => null, 'testid' => 'areaSwitch', 'label' => 'Switch between the public pages and the admin pages'])
@php
    if (! in_array($area, ['member', 'admin'], true)) {
        throw new InvalidArgumentException('The switch stands on the member side or the admin side, not '.$area.'.');
    }
@endphp
<nav {{ $attributes->class(['mh-switch']) }} aria-label="{{ $label }}" data-testid="{{ $testid }}">
    <a href="{{ $memberHref ?? route('portal.home') }}" @if ($area === 'member') aria-current="true" @endif>Public</a>
    <a href="{{ $adminHref ?? route('admin.home') }}" @if ($area === 'admin') aria-current="true" @endif>Admin</a>
</nav>
