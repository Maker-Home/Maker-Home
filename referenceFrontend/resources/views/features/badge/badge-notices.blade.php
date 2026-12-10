{{--
    The badge's sentences for a phone that is being set up or cannot show a code, each hidden until the
    badge's script (public/assets/portal/badge.js) shows the one that fits: setting up, offline, signed
    out, a browser that cannot, the most phones allowed, revoked with Set up this phone again, failed with
    the frontend's sentence, the line that says the phone is offline while the code still works, and how
    far off the phone's clock is, and the line that says to add the site to the home screen, shown on an
    iPhone whose browser has not, since that browser keeps the badge's key only seven days otherwise
    (POR-4). The badge page and the badge's dialog both draw them.
--}}
<p class="mb-0" data-mh-badge-notice="setUp" hidden>Setting up this phone.</p>
<p class="mb-0" data-mh-badge-notice="offline" hidden>Connect once to set up your badge.</p>
<p class="mb-0" data-mh-badge-notice="signIn" hidden>Sign in to set up your badge. <a href="{{ route('signIn.start', ['returnTo' => route('portal.badge', [], false)], false) }}">Sign in</a></p>
<p class="mb-0" data-mh-badge-notice="unsupported" hidden>This browser cannot show a badge. Update it to its newest version. Until then, use your access card at the reader.</p>
<p class="mb-0" data-mh-badge-notice="limit" hidden>You have set up the most phones allowed. Revoke one first, then open this page again. <a href="{{ route('portal.security', [], false) }}#badgePhonesTitle">Phones with your badge</a></p>
<div data-mh-badge-notice="revoked" hidden>
    <p>This phone's badge was revoked.</p>
    <x-button variant="primary" type="button" data-mh-badge-again>Set up this phone again</x-button>
</div>
<p class="mb-0" data-mh-badge-notice="failed" hidden>Your badge could not be set up just now. <span data-field="message"></span></p>
<p class="mb-0" data-mh-badge-network hidden>You are offline. Your badge still works.</p>
<p class="mb-0" data-mh-badge-install hidden>Add this site to your home screen to keep your badge: tap Share, then Add to Home Screen.</p>
<p class="mb-0" data-mh-badge-notice="clock" hidden>This phone's clock is <span data-field="seconds"></span> seconds off. Set it to update automatically.</p>
