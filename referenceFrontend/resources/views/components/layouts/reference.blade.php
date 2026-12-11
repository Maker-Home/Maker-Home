{{--
    The layout of Frontend components, the reference of the kit (docs/design.md ADM-20), one steady frame
    for the overview, each group of the kit and each group of the theme, drawn by the kit's shell
    (x-layouts.page) with its menu down the side as the admin layout's is: the header with the brand,
    which is the organization's name and leads to the app's home, the title Frontend components, which
    leads to the overview, and on the right the account menu where someone is signed in, as the public
    layout draws it, and nothing where nobody is; no search. On a phone the menu is a sheet the header's
    menu button opens.

    The menu is App\Support\Kit\ReferenceMenu, its four sections each a group of the menu: the one that
    holds the page shown is open, with that page's entry marked by its route, and Kit is open on the
    overview. An entry whose page is drawn in an app's layout says which, in two words after its name.
    The theme is the person's choice where someone is signed in, and light where nobody is, as the shell
    draws it for every page. `width` is the page's word for its width (App\Enums\PageWidth).
--}}
@props(['title', 'width' => 'full'])
@inject('reference', 'App\Support\Kit\ReferenceMenu')
@php
    $signedIn = app(\App\Services\SignIn\SignedInSession::class)->isSignedIn();
    $route = request()->route();
    $shownRoute = $route instanceof \Illuminate\Routing\Route ? $route->getName() : null;
    $shownParameters = $route instanceof \Illuminate\Routing\Route ? $route->parameters() : [];
    $sections = $reference->sections();
    $holding = array_values(array_filter($sections, static fn (\App\Support\Kit\ReferenceMenuSection $section): bool => $section->hasPageShown($shownRoute, $shownParameters)));
    $open = $holding === [] ? $reference->kit()->key : $holding[0]->key;
@endphp
<x-layouts.page :title="$title" area="admin" :width="$width" :home="$signedIn ? route('portal.home') : route('public.home')">
    <x-slot:heading>
        <a class="mh-header__title" href="{{ route('kit.components') }}" data-testid="referenceTitle">Frontend components</a>
    </x-slot:heading>
    <x-slot:menu>
        <x-menu variant="side" label="Frontend components" testid="referenceNavigation">
            @foreach ($sections as $section)
                <x-menu.group :label="$section->label" :open="$section->key === $open" data-testid="menuGroup-{{ $section->key }}">
                    @foreach ($section->entries as $entry)
                        <x-menu.entry :href="route($entry->routeName, $entry->parameters)" :label="$entry->label" :detail="$entry->layout" :current="$entry->opens($shownRoute, $shownParameters)" />
                    @endforeach
                </x-menu.group>
            @endforeach
        </x-menu>
    </x-slot:menu>
    @if ($signedIn)
        <x-slot:actions>
            <x-feature::shell.account-menu>
                <x-menu.entry :href="route('portal.home')" label="Your home" />
                <x-menu.entry :href="route('portal.profile')" label="Profile" />
            </x-feature::shell.account-menu>
        </x-slot:actions>
    @endif
    {{ $slot }}
</x-layouts.page>
