{{--
    The component pages' overview in the kit's own shell (App\Http\Controllers\Kit\ShowComponentShell), in the area
    $area names (App\Enums\PageArea): the header, the area's menu with sample entries and groups, the
    badge button on a phone, the switch for the member's and the admin's areas, and the account menu, or
    "Sign in" for the public one. The badge button leads to the kit's badge page.
    Every entry leads back to this page. The menu carries the area's test id, as a layout's does.
--}}
@php
    $here = route('kit.shell', ['area' => $area->value]);
    $switch = $area === \App\Enums\PageArea::Public ? null : $area->value;
    $testids = ['public' => 'publicNavigation', 'member' => 'portalNavigation', 'admin' => 'adminNavigation'];
    $labels = ['public' => 'Pages', 'member' => 'Your pages', 'admin' => 'Admin screens'];
@endphp
<x-layouts.page title="Frontend components" :area="$area->value" site-name="Sample organization" :home="$here">
    <x-slot:menu>
        <x-menu :variant="$area->menuDownTheSide() ? 'side' : 'top'" :label="$labels[$area->value]" :testid="$testids[$area->value]">
            @if ($switch !== null)
                <x-slot:before>
                    <x-feature::shell.area-switch :area="$switch" :member-href="route('kit.shell', ['area' => 'member'])" :admin-href="route('kit.shell', ['area' => 'admin'])" testid="areaSwitchInMenu" />
                </x-slot:before>
            @endif
            @if ($area === \App\Enums\PageArea::Admin)
                <x-menu.entry :href="$here" label="Home" current />
                <x-menu.group label="People" open>
                    <x-menu.entry :href="$here" label="People" />
                    <x-menu.entry :href="$here" label="Plans" />
                </x-menu.group>
                <x-menu.group label="Messages and pages">
                    <x-menu.entry :href="$here" label="Notifications" />
                </x-menu.group>
                <x-menu.group label="Reports and records">
                    <x-menu.entry :href="$here" label="Audit trail" />
                </x-menu.group>
                <x-menu.group label="Set up">
                    <x-menu.entry :href="$here" label="Roles" />
                    <x-menu.entry :href="$here" label="Needs attention" />
                    <x-menu.entry :href="$here" label="Settings" />
                </x-menu.group>
                <x-menu.group label="Connections">
                    <x-menu.entry :href="$here" label="Plugins" />
                    <x-menu.entry :href="$here" label="API keys" />
                    <x-menu.entry :href="$here" label="Clients" />
                </x-menu.group>
                <x-menu.group label="System">
                    <x-menu.entry :href="$here" label="Jobs" />
                    <x-menu.entry :href="$here" label="Log" />
                    <x-menu.entry :href="$here" label="Backups" />
                </x-menu.group>
            @elseif ($area === \App\Enums\PageArea::Member)
                <x-menu.entry :href="$here" label="Home" current />
                <x-menu.group label="Membership">
                    <x-menu.entry :href="$here" label="Membership" />
                    <x-menu.entry :href="$here" label="Account" />
                </x-menu.group>
            @else
                <x-menu.entry :href="$here" label="Home" current />
                <x-menu.group label="More">
                    <x-menu.entry :href="$here" label="Mailing lists" />
                </x-menu.group>
            @endif
        </x-menu>
    </x-slot:menu>
    <x-slot:actions>
        @if ($switch !== null)
            <x-feature::badge.badge-button :href="route('kit.sketch', ['sketch' => 'badge'])" />
            <x-feature::shell.area-switch :area="$switch" :member-href="route('kit.shell', ['area' => 'member'])" :admin-href="route('kit.shell', ['area' => 'admin'])" />
            <x-feature::shell.account-menu name="Sample Person" email="someone@example.org">
                <x-menu.entry :href="$here" label="Profile" />
            </x-feature::shell.account-menu>
        @else
            <x-button variant="primary" :href="route('signIn.start')">Sign in</x-button>
        @endif
    </x-slot:actions>

    <x-page-header title="Frontend components" :back="route('public.home')" back-label="Home">
        The parts of the kit the pages are built from, in the kit's own shell, in the {{ $area->value }} area. Each group's page draws its parts in a face's layout.
        <x-slot:actions>
            @include('kit.layouts', ['shown' => 'shell-'.$area->value])
        </x-slot:actions>
    </x-page-header>
    @include('kit.overview', ['linkFace' => null])
</x-layouts.page>
