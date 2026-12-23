{{--
    The badge button in a layout's header for a member: the QR icon alone, leading to the badge page
    (`href`), or with script on opening the badge's dialog over the page (POR-4). It is drawn on a phone
    alone, under 62rem.
--}}
@props(['href', 'testid' => 'badgeButton'])
<a {{ $attributes->class(['mh-badge-button']) }} href="{{ $href }}" aria-label="Show my membership QR code" data-testid="{{ $testid }}"><x-icon name="qrcode" /></a>
