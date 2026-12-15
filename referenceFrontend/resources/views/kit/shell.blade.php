{{--
    The component pages' overview in the kit's own shell (App\Http\Controllers\Kit\ShowComponentShell), in the area
    $area names (App\Enums\PageArea): the header, the area's menu with sample entries and groups, the
    badge button on a phone, the switch for the member's and the admin's areas, and the account menu, or
    "Sign in" for the public one. The badge button leads to the kit's badge page. Its way back leads to
    the overview of Frontend components.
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
                <x-menu.entry :href="$here" label="People" />
                <x-menu.group label="Access">
                    <x-menu.entry :href="$here" label="Access record" />
                    <x-menu.entry :href="$here" label="Certifications" />
                </x-menu.group>
                <x-menu.group label="Communications">
                    <x-menu.entry :href="$here" label="Mailing lists" />
                    <x-menu.entry :href="$here" label="Notifications" />
                </x-menu.group>
                <x-menu.group label="Programs" open>
                    <x-menu.entry :href="$here" label="Programs" marked />
                    <x-menu.entry :href="$here" label="Sessions" marked />
                    <x-menu.entry :href="$here" label="Categories" />
                    <x-menu.entry :href="$here" label="Closures" />
                </x-menu.group>
                <x-menu.group label="Reports">
                    <x-menu.entry :href="$here" label="Audit trail" />
                    <x-menu.entry :href="$here" label="Reports" />
                </x-menu.group>
                <x-menu.group label="Sys Settings">
                    <x-menu.entry :href="$here" label="Backups" />
                    <x-menu.entry :href="$here" label="Jobs" />
                    <x-menu.entry :href="$here" label="System log" />
                </x-menu.group>
                <x-menu.group label="Developer" secondary>
                    <x-menu.entry :href="$here" label="API documentation" />
                    <x-menu.entry :href="$here" label="API keys" />
                    <x-menu.entry :href="$here" label="Apps" />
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

    <x-page-header title="Frontend components" :back="route('kit.components')" back-label="Frontend components">
        The parts of the kit the pages are built from, in the kit's own shell, in the {{ $area->value }} area.
    </x-page-header>
    @include('kit.overview')
</x-layouts.page>
