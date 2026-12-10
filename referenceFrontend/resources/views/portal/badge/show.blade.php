{{--
    The badge page (App\Http\Controllers\Portal\Badge\ShowBadge), the one page the service worker keeps,
    which it answers in place of any page of the portal opened with no network (POR-3, ACC-28): the code
    on the white panel, the line for the next code, the member's name and the line under them, in the
    badge's layout. It holds nothing of a person and no forgery
    secret, and draws nothing of membership or standing (D263). The badge's script
    (public/assets/portal/badge.js) draws the code with the QR code encoder, fills in the name from the
    badge's own record on the phone, and shows the one notice that fits, each with textContent, and the
    line that says the phone is offline while the browser reports no network (POR-3). Until it runs,
    the heading is "Your badge". It names the manifest and loads the portal's own script, as every page
    of the portal does (<x-layouts.portal>), so the badge page, which the manifest's shortcut opens,
    installs the portal and registers the service worker too (POR-2, POR-4).
--}}
@inject('shell', 'App\Support\Portal\PortalShell')
<x-layouts.badge title="Your badge" :close="route('portal.home', [], false)" :home="route('portal.home', [], false)" name="Your badge">
    <x-slot:head>
        <link rel="manifest" href="{{ route('portal.shell.manifest', [], false) }}">
    </x-slot:head>
    <x-slot:scripts>
        <script src="{{ $shell->addressOf(\App\Support\Portal\PortalShell::SCRIPT) }}" data-service-worker="{{ $shell->workerAddress(route('portal.shell.worker', [], false)) }}" data-worker-scope="/portal" data-update-browser="{{ route('portal.shell.updateBrowser', [], false) }}" defer></script>
        <script src="{{ $shell->addressOf(\App\Support\Portal\PortalShell::ENCODER) }}" defer></script>
        <script src="{{ $shell->addressOf(\App\Support\Portal\PortalShell::BADGE_SCRIPT) }}" data-mh-badge="page" data-enroll-address="{{ route('portal.badge.enroll', [], false) }}" data-enrollment-address="{{ route('portal.badge.enroll', [], false) }}" data-time-address="{{ route('portal.badge.time', [], false) }}" defer></script>
    </x-slot:scripts>
    <x-slot:notice>
        <x-feature::badge.badge-notices />
        <noscript><p class="mb-0">Turn on JavaScript to show your badge.</p></noscript>
    </x-slot:notice>
</x-layouts.badge>
