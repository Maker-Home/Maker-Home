{{--
    The admin screens' layout (docs/design.md section 13), in the kit's shell (x-layouts.page, the admin
    area): the header across the top with the brand, which is the organization's name as the API answers it
    (OPS-9) and leads to the admin home; the switch to the member's pages; and the account menu, with who is
    signed in, their profile, the one way to their sign-in and security (SEC-2, POR-16) and the sign-out
    form. The menu stands down the left side of a wide screen and scrolls by itself; on a phone it is a
    sheet the header's menu button opens, with the switch first.

    The menu is $adminMenu, in its groups (App\Support\Admin\AdminMenu::sectionsFor()); each screen adds
    its entry in its own service provider and never edits this file to add itself. Every entry is drawn:
    one whose permissions the person holds none of is disabled, with no link, says in the kit's one
    sentence that they do not have permission for it, and is never marked as the page shown. Each group is a
    <details> element, open when it holds the page shown, so the menu works with script off; the Developer
    group is drawn as a secondary one, grey and set apart at the foot (docs/design.md ADM-20). An entry its
    group marks as most come for is drawn marked, first in its group (ADM-22). The switch is drawn only where
    $showsSwitch says the API gives the person a permission a role gives, so a member with no role, who
    holds only what their standing gives, never sees it; the
    account menu shows $accountName, $accountAddress and the picture $accountPhoto names as the read of who is calling answers them. All five come from
    App\Providers\AdminServiceProvider. `width` is the page's word for its width (App\Enums\PageWidth). The
    dialog that confirms it is you is drawn by the page shell.

    The header holds the search box (<x-search-box>) and, where the box has no room, the magnifier that opens the same search in a bar under the header (<x-search-bar>), which sends its words to the admin area's results
    page, with assets/search.js, its key "/", ahead of the page's own `scripts`. On a phone it holds the
    badge button (<x-feature::badge.badge-button>), first on the right, which opens the badge's dialog
    (<x-feature::badge.badge-dialog>) over the page, drawn by the badge's script (public/assets/portal/badge.js) with the
    QR code encoder; with script off it leads to the badge page.
--}}
@props(['title', 'scripts' => null, 'width' => 'full'])
@inject('organization', 'App\Services\Admin\OrganizationTime')
@inject('shell', 'App\Support\Portal\PortalShell')
<x-layouts.page :title="$title" :site-name="$organization->name()" area="admin" :width="$width" :home="route('admin.home')">
    <x-slot:scripts>
        <script src="/assets/search.js?v={{ (int) filemtime(public_path('assets/search.js')) }}" defer></script>
        <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::ENCODER) }}" defer></script>
        <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::BADGE_SCRIPT) }}" data-mh-badge="dialog" defer></script>
        {{ $scripts }}
    </x-slot:scripts>
    <x-slot:search>
        <x-search-box :action="route('admin.search')" />
    </x-slot:search>
    <x-slot:searchBar>
        <x-search-bar :action="route('admin.search')" />
    </x-slot:searchBar>
    <x-slot:menu>
        <x-menu variant="side" label="Admin screens" testid="adminNavigation">
            @if ($showsSwitch)
                <x-slot:before>
                    <x-feature::shell.area-switch area="admin" testid="areaSwitchInMenu" />
                </x-slot:before>
            @endif
            @foreach ($adminMenu as $section)
                @if ($section->group === null)
                    @foreach ($section->entries as $entry)
                        <x-menu.entry :href="route($entry->routeName).($entry->fragment !== null ? '#'.$entry->fragment : '')" :label="$entry->label" :current="request()->routeIs($entry->routeName)" :no-permission="$entry->disabled" :marked="$entry->marked" />
                    @endforeach
                @else
                    <x-menu.group :label="(string) $section->group->label()" :open="$section->open" :secondary="$section->group->isSecondary()" data-testid="menuGroup-{{ $section->group->value }}">
                        @foreach ($section->entries as $entry)
                            <x-menu.entry :href="route($entry->routeName).($entry->fragment !== null ? '#'.$entry->fragment : '')" :label="$entry->label" :current="request()->routeIs($entry->routeName)" :no-permission="$entry->disabled" :marked="$entry->marked" />
                        @endforeach
                    </x-menu.group>
                @endif
            @endforeach
        </x-menu>
    </x-slot:menu>
    <x-slot:actions>
        <x-feature::badge.badge-button :href="route('portal.badge', [], false)" />
        @if ($showsSwitch)
            <x-feature::shell.area-switch area="admin" />
        @endif
        <x-feature::shell.account-menu :name="$accountName" :email="$accountAddress" :photo="$accountPhoto">
            <x-menu.entry :href="route('portal.profile')" label="Profile" />
        </x-feature::shell.account-menu>
    </x-slot:actions>
    {{ $slot }}
    <x-feature::badge.badge-dialog />
</x-layouts.page>
