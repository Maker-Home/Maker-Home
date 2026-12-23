{{--
    The badge page's layout for a member: the one screen made to be held up to a reader, on the page shell
    with no menu, the code on a white panel as large as the phone's screen allows, the line for the next
    code, the member's name and the badge's foot (ACC-5, POR-4). Nothing of membership is drawn, and the
    worker keeps the page, so it draws no sign-out form. The slot is what the panel holds; `notice`, `head`,
    `scripts` and `siteName` are passed on as the badge page gives them.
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
