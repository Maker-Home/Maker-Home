{{--
    The strip of tabs the person's sign-in and security pages share, so each leads to the others: how they
    sign in (/portal/security/signIn, with the pages that change the password, the sign-in address and the
    second factors under it), where they are signed in, and their personal tokens. The last two are parts
    of one page, /portal/security, so the tokens' tab leads to its part of that page. The account menu's
    "Sign-in and security" is the one way into them (docs/design.md SEC-2, POR-16). It is drawn by the
    kit's tabs (.mh-tabs) and holds nothing of the person.
--}}
@php
    $signInShown = request()->routeIs('portal.security.signIn', 'portal.security.password*', 'portal.security.signInAddress*', 'portal.secondFactors*', 'portal.security.passkeys*');
    $sessionsShown = request()->routeIs('portal.security');
@endphp
<nav class="mh-tabs" aria-label="Sign-in and security" data-testid="securityTabs">
    <a href="{{ route('portal.security.signIn') }}" @if ($signInShown) aria-current="page" @endif>How you sign in</a>
    <a href="{{ route('portal.security') }}" @if ($sessionsShown) aria-current="page" @endif>Where you are signed in</a>
    <a href="{{ route('portal.security') }}#tokensTitle">Personal access tokens</a>
</nav>
