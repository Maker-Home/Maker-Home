{{--
    The badge page (App\Http\Controllers\Portal\Badge\ShowBadge), the second generic page the service
    worker keeps (POR-3, ACC-28): the code on the white panel, the line for the next code, the member's
    name and the line under them, in the badge's layout. It holds nothing of a person and no forgery
    secret, and draws nothing of membership or standing (D263). The badge's script
    (public/assets/portal/badge.js) draws the code with the QR code encoder, fills in the name from what
    the portal kept on the phone, and shows the one notice that fits, each with textContent, and the
    line that says the phone is offline while the browser reports no network (POR-3). Until it runs,
    the heading is "Your badge".
--}}
@inject('shell', 'App\Support\Portal\PortalShell')
<x-layouts.badge title="Your badge" :close="route('portal.home', [], false)" :home="route('portal.home', [], false)" name="Your badge">
    <x-slot:scripts>
        <script src="{{ $shell->addressOf(\App\Support\Portal\PortalShell::ENCODER) }}" defer></script>
        <script src="{{ $shell->addressOf(\App\Support\Portal\PortalShell::BADGE_SCRIPT) }}" data-mh-badge="page" data-enroll-address="{{ route('portal.badge.enroll', [], false) }}" data-enrollment-address="{{ route('portal.badge.enroll', [], false) }}" data-time-address="{{ route('portal.badge.time', [], false) }}" defer></script>
    </x-slot:scripts>
    <x-slot:notice>
        <p class="mb-0" data-mh-badge-notice="setUp" hidden>Setting up this phone.</p>
        <p class="mb-0" data-mh-badge-notice="offline" hidden>Connect once to set up your badge.</p>
        <p class="mb-0" data-mh-badge-notice="signIn" hidden>Sign in to set up your badge. <a href="{{ route('signIn.start', ['returnTo' => route('portal.badge', [], false)], false) }}">Sign in</a></p>
        <p class="mb-0" data-mh-badge-notice="unsupported" hidden>This browser cannot show a badge. Update it to its newest version. Until then, use your access card at the reader.</p>
        <p class="mb-0" data-mh-badge-notice="limit" hidden>You have set up the most phones allowed. Revoke one first, then open this page again. <a href="{{ route('portal.security', [], false) }}#badgePhonesTitle">Phones with your badge</a></p>
        <div data-mh-badge-notice="revoked" hidden>
            <p>This phone's badge was revoked.</p>
            <button type="button" class="btn btn-primary" data-mh-badge-again>Set up this phone again</button>
        </div>
        <p class="mb-0" data-mh-badge-notice="failed" hidden>Your badge could not be set up just now. <span data-field="message"></span></p>
        <p class="mb-0" data-mh-badge-network hidden>You are offline. Your badge still works.</p>
        <p class="mb-0" data-mh-badge-notice="clock" hidden>This phone's clock is <span data-field="seconds"></span> seconds off. Set it to update automatically.</p>
        <noscript><p class="mb-0">Turn on JavaScript to show your badge.</p></noscript>
    </x-slot:notice>
</x-layouts.badge>
