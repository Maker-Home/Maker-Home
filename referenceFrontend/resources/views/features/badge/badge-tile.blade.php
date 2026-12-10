{{--
    The badge tile on the member's home: one large link to the badge page (`href`), which opens the badge's
    dialog (<x-feature::badge.badge-dialog>) over the page where script runs, the QR icon on a white
    square, then "Show my membership QR code" over "Works with no signal.". It is drawn on a phone alone,
    under 62rem, first on the page; from 62rem the stylesheet hides it.
    Classes: .mh-badge-tile, .mh-badge-tile__icon, .mh-badge-tile__title, .mh-badge-tile__line.
--}}
@props(['href', 'testid' => 'badgeTile'])
<a {{ $attributes->class(['mh-badge-tile']) }} href="{{ $href }}" data-testid="{{ $testid }}">
    <span class="mh-badge-tile__icon"><x-icon name="qrcode" /></span>
    <span class="mh-badge-tile__text">
        <span class="mh-badge-tile__title">Show my membership QR code</span>
        <span class="mh-badge-tile__line">Works with no signal.</span>
    </span>
</a>
