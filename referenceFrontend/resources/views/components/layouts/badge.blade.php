{{--
    The badge page's layout: the one screen made to be held up to a reader. It stands on the page shell
    (<x-layouts.page>, kept: the worker keeps it, so it draws no sign-out form) with no menu: the header holds the organization's name, leading to `home`, and
    Close, a round link to `close`, which the badge's script turns into a step back to the page the badge
    was opened from, where there is one. Under it, the code on a white panel, as large as the phone's screen
    allows while the lines under it still fit; then `turn`, the line that says when the next code comes;
    the member's name (`name`) as the page's heading; and "Works with no signal. Hold it up to the
    reader.", drawn by <x-feature::badge.badge-body>, which the badge's dialog draws too. Nothing of membership is drawn.

    The slot is what the panel holds: the code, which the badge page draws, or a placeholder.
    `notice`, a slot, is drawn under the line for the next code and is read aloud: the badge page's
    sentences for a phone that is being set up or cannot show a code (<x-feature::badge.badge-notices>).
    `head`, a slot, is passed on to the shell's head: the badge page's manifest link.
    `scripts`, a slot, is passed on to the shell: the badge page's own script files.
    `siteName` is passed on to the shell, for a page that must ask the API nothing.
    Class: .mh-badge-close.
--}}
@props(['title', 'close', 'home' => null, 'siteName' => null, 'name' => '', 'turn' => '', 'notice' => null, 'head' => null, 'scripts' => null])
<x-layouts.page :title="$title" area="member" width="reading" :site-name="$siteName" :home="$home" kept>
    <x-slot:head>{{ $head }}</x-slot:head>
    <x-slot:scripts>{{ $scripts }}</x-slot:scripts>
    <x-slot:actions>
        <a class="mh-badge-close" href="{{ $close }}" aria-label="Close" data-testid="badgeClose"><x-icon name="x" /></a>
    </x-slot:actions>
    <x-feature::badge.badge-body :name="$name" :turn="$turn" :notice="$notice">{{ $slot }}</x-feature::badge.badge-body>
</x-layouts.page>
