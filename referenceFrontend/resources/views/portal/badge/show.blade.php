{{--
    The badge page for a member, the one page the service worker keeps and answers in place of any page of
    the portal opened with no network: the badge in its layout, holding nothing of a person and no forgery
    secret, and drawing nothing of membership or standing (ACC-5, ACC-28, POR-3, POR-4). The badge's script
    draws the code, fills in the name from the badge's own record on the phone and shows the one notice that
    fits; until it runs the heading is "Your badge". It names the manifest and loads the portal's own
    script, so the page the manifest's shortcut opens installs the portal and registers the worker too
    (POR-2).
--}}
@inject('shell', 'App\Support\Portal\PortalShell')
<x-layouts.badge title="Your badge" :close="route('portal.home', [], false)" :home="route('portal.home', [], false)" name="Your badge">
    <x-slot:head>
        <link rel="manifest" href="{{ route('portal.shell.manifest', [], false) }}">
    </x-slot:head>
    <x-slot:scripts>
        <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::SCRIPT) }}" data-service-worker="{{ $shell->workerUrl(route('portal.shell.worker', [], false)) }}" data-worker-scope="/portal" data-update-browser="{{ route('portal.shell.updateBrowser', [], false) }}" defer></script>
        <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::ENCODER) }}" defer></script>
        <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::BADGE_SCRIPT) }}" data-mh-badge="page" data-enroll-address="{{ route('portal.badge.enroll', [], false) }}" data-enrollment-address="{{ route('portal.badge.enroll', [], false) }}" data-time-address="{{ route('portal.badge.time', [], false) }}" defer></script>
    </x-slot:scripts>
    <x-slot:notice>
        <x-feature::badge.badge-notices />
        <noscript><p class="mb-0">Turn on JavaScript to show your badge.</p></noscript>
    </x-slot:notice>
</x-layouts.badge>
