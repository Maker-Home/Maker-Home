{{--
    The badge tile on the member's home: one large link to the badge page (`href`), which opens the badge's
    dialog where script runs, drawn on a phone alone, under 62rem, first on the page (POR-4).
--}}
@props(['href', 'testid' => 'badgeTile'])
<a {{ $attributes->class(['mh-badge-tile']) }} href="{{ $href }}" data-testid="{{ $testid }}">
    <span class="mh-badge-tile__icon"><x-icon name="qrcode" /></span>
    <span class="mh-badge-tile__text">
        <span class="mh-badge-tile__title">Show my membership QR code</span>
        <span class="mh-badge-tile__line">Works with no signal.</span>
    </span>
</a>
