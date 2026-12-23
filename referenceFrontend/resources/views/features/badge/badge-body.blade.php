{{--
    The badge itself, as the badge page and the badge's dialog both draw it for a member: the code on a
    white panel, the line for the next code, the notices read aloud, the member's name and the foot (ACC-5,
    POR-4). The slot is what the panel holds, read aloud as the membership QR code and hidden from screen
    readers; `heading` is the name's element, h1 on the badge page and h2 in the dialog.
--}}
@props(['name' => '', 'turn' => '', 'notice' => null, 'heading' => 'h1'])
<div class="mh-badge" data-testid="badge">
    <div class="mh-badge__code" role="img" aria-label="Your membership QR code" data-testid="badgeCode">
        <div class="mh-badge__drawing" aria-hidden="true">{{ $slot }}</div>
    </div>
    <p class="mh-badge__turn" data-testid="badgeTurn">{{ $turn }}</p>
    @if ($notice !== null)
        <div class="mh-badge__notice mt-3" role="status" data-testid="badgeNotice">{{ $notice }}</div>
    @endif
    <{{ $heading }} class="mh-badge__name" data-testid="badgeName">{{ $name }}</{{ $heading }}>
    <p class="mh-badge__foot">Works with no signal. Hold it up to the reader.</p>
</div>
