{{--
    One approved sketch drawn whole from the kit's parts, with placeholder words
    (App\Http\Controllers\Kit\ShowSketch): the shell of the sketch's area, its menu with the page shown
    filled and, on the right, Sign in as the small button or, for a member's page, the
    account menu, with the badge button before it on the member's home; then the sketch's own page,
    kit/sketches/{sketch}. The visitor's home passes the headline block to the shell's `lead`. The badge
    page is drawn by its own layout, kit/sketches/badge. Every link leads to a page of the kit, and no
    sample button sends anything; the account menu's Preferences is the real one, whose theme control shows
    a member's sketch in each theme, and a visitor's is light.

    $sketch is the sketch (App\Enums\KitSketch), $home the address of the visitor's home, $memberHome the
    member's and $badgePage the badge page's, $here this page's, $today now in the organization's time
    zone and $sessions the calendar's lines.
--}}
@if ($sketch === \App\Enums\KitSketch::Badge)
    @include('kit.sketches.badge')
@else
    <x-layouts.page :title="$sketch->title()" :area="$sketch->area()->value" site-name="Sample organization" :home="$sketch === \App\Enums\KitSketch::MemberHome ? $memberHome : $home">
        @if ($sketch === \App\Enums\KitSketch::VisitorHome)
            <x-slot:lead>
                <x-hero eyebrow="Classes and events" title="A sample headline, in the organization's own words.">A sample line under it, which the organization writes too.</x-hero>
            </x-slot:lead>
        @endif
        <x-slot:menu>
            @if ($sketch === \App\Enums\KitSketch::MemberHome)
                <x-menu variant="top" label="Your pages" testid="portalNavigation">
                    <x-menu.entry :href="$memberHome" label="Home" current />
                </x-menu>
            @else
                <x-menu variant="top" label="Pages" testid="publicNavigation">
                    <x-menu.entry :href="$home" label="Home" current />
                </x-menu>
            @endif
        </x-slot:menu>
        <x-slot:actions>
            @if ($sketch === \App\Enums\KitSketch::MemberHome)
                <x-feature::badge.badge-button :href="$badgePage" />
            @endif
            @if ($sketch->asMember())
                <x-feature::shell.account-menu name="Sample Person" email="someone@example.org">
                    <x-menu.entry :href="$sketch === \App\Enums\KitSketch::MemberHome ? $memberHome : $home" label="Your home" />
                </x-feature::shell.account-menu>
            @else
                <x-button variant="primary" :href="route('signIn.start')" testid="signInLink">Sign in</x-button>
            @endif
        </x-slot:actions>
        @include('kit.sketches.'.$sketch->value)
    </x-layouts.page>
@endif
