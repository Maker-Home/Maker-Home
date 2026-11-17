{{--
    The badge page's layout: the one screen made to be held up to a reader. It stands on the page shell
    (<x-layouts.page>) with no menu: the header holds the organization's name, leading to `home`, and
    Close, a round link to `close`. Under it, the code on a white panel, as large as the phone's screen
    allows while the lines under it still fit; then `turn`, the line that says when the next code comes;
    the member's name (`name`) as the page's heading; and "Works with no signal. Hold it up to the
    reader.". Nothing of membership is drawn.

    The slot is what the panel holds: the code, which the badge page draws, or a placeholder. The panel is
    read aloud as "Your membership QR code", and what it holds is hidden from screen readers.
    `notice`, a slot, is drawn under the line for the next code and is read aloud: the badge page's
    sentences for a phone that is being set up or cannot show a code, with their links and buttons.
    `scripts`, a slot, is passed on to the shell: the badge page's own script files.
    `siteName` is passed on to the shell, for a page that must ask the API nothing.
    Classes: .mh-badge-close, .mh-badge, .mh-badge__code, .mh-badge__drawing, .mh-badge__turn,
    .mh-badge__name, .mh-badge__foot.
--}}
@props(['title', 'close', 'home' => null, 'siteName' => null, 'name' => '', 'turn' => '', 'notice' => null, 'scripts' => null])
<x-layouts.page :title="$title" area="member" width="reading" :site-name="$siteName" :home="$home">
    <x-slot:scripts>{{ $scripts }}</x-slot:scripts>
    <x-slot:actions>
        <a class="mh-badge-close" href="{{ $close }}" aria-label="Close" data-testid="badgeClose"><x-icon name="x" /></a>
    </x-slot:actions>
    <div class="mh-badge" data-testid="badge">
        <div class="mh-badge__code" role="img" aria-label="Your membership QR code" data-testid="badgeCode">
            <div class="mh-badge__drawing" aria-hidden="true">{{ $slot }}</div>
        </div>
        <p class="mh-badge__turn" data-testid="badgeTurn">{{ $turn }}</p>
        @if ($notice !== null)
            <div class="mh-badge__notice mt-3" role="status" data-testid="badgeNotice">{{ $notice }}</div>
        @endif
        <h1 class="mh-badge__name" data-testid="badgeName">{{ $name }}</h1>
        <p class="mh-badge__foot">Works with no signal. Hold it up to the reader.</p>
    </div>
</x-layouts.page>
