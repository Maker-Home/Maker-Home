{{--
    The badge itself, as the badge page and the badge's dialog both draw it: the code on a white panel, as
    large as the phone's screen allows while the lines under it still fit; then `turn`, the line that says
    when the next code comes; `notice`, a slot read aloud, with the sentences for a phone that is being set
    up or cannot show a code; the member's name (`name`) as a heading; and "Works with no signal. Hold it
    up to the reader.". Nothing of membership is drawn.

    The slot is what the panel holds: the code, which the badge's script draws, or a placeholder. The panel
    is read aloud as "Your membership QR code", and what it holds is hidden from screen readers. `heading`
    is the name's element: h1 on the badge page, h2 in the dialog over a page.
    Classes: .mh-badge, .mh-badge__code, .mh-badge__drawing, .mh-badge__turn, .mh-badge__notice,
    .mh-badge__name, .mh-badge__foot.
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
