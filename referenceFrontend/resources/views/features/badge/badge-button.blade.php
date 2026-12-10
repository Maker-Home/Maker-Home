{{--
    The badge button in a layout's header: the QR icon alone, read aloud as "Show my membership QR code",
    leading to the badge page (`href`); with script on, it opens the badge's dialog (<x-feature::badge.badge-dialog>)
    over the page instead. It is drawn on a phone alone, under 62rem; from 62rem the
    stylesheet hides it. A layout places it in its `actions`, before the switch and the account menu.
    Class: .mh-badge-button.
--}}
@props(['href', 'testid' => 'badgeButton'])
<a {{ $attributes->class(['mh-badge-button']) }} href="{{ $href }}" aria-label="Show my membership QR code" data-testid="{{ $testid }}"><x-icon name="qrcode" /></a>
