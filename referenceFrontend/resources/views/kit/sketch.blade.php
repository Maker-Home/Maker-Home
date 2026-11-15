{{--
    One approved sketch drawn whole from the kit's parts, with placeholder words
    (App\Http\Controllers\Kit\ShowSketch): the shell of the public area, its menu with the page shown
    filled and, on the right, Sign in as the small button or, for the member's panel, the account menu;
    then the sketch's own page, kit/sketches/{sketch}. The visitor's home passes the headline block to the
    shell's `lead`. Every link leads to a page of the kit, and no sample button sends anything.

    $sketch is the sketch (App\Enums\KitSketch), $home the address of the visitor's home, $here this
    page's, $today now in the organization's time zone and $events the calendar's lines.
--}}
<x-layouts.page :title="$sketch->title()" area="public" site-name="Sample organization" :home="$home">
    @if ($sketch === \App\Enums\KitSketch::VisitorHome)
        <x-slot:lead>
            <x-hero eyebrow="Classes and events" title="A sample headline, in the organization's own words.">A sample line under it, which the organization writes too.</x-hero>
        </x-slot:lead>
    @endif
    <x-slot:menu>
        <x-menu variant="top" label="Pages" testid="publicNavigation">
            <x-menu.entry :href="$home" label="Classes and events" current />
        </x-menu>
    </x-slot:menu>
    <x-slot:actions>
        @if ($sketch->asMember())
            <x-account-menu name="Sample Person" email="someone@example.org">
                <x-menu.entry :href="$home" label="Your home" />
            </x-account-menu>
        @else
            <a class="btn btn-primary" href="{{ route('signIn.start') }}" data-testid="signInLink">Sign in</a>
        @endif
    </x-slot:actions>
    @include('kit.sketches.'.$sketch->value)
</x-layouts.page>
