{{--
    The strip of tabs the person's sign-in and security pages share, so each leads to the others: how they
    sign in (/portal/security/signIn, with the pages that change the password and the sign-in address, and
    the steps that add a second factor and show new recovery codes, under it), where they are signed in, and their personal tokens. The last two are parts
    of one page, /portal/security, so the tokens' tab leads to its part of that page. The account menu's
    "Sign-in and security" is the one way into them (docs/design.md SEC-2, POR-16). It is drawn by the
    kit's tabs (.mh-tabs) and holds nothing of the person. A tab that leads back to the page it is drawn on
    redraws that page's parts in place (public/assets/parts.js): How you sign in every part it draws, and
    Where you are signed in its three lists, on their first pages; from any other page each is a plain link, since
    that page draws none of those parts. On the page of the tokens their tab is a link to their heading.
--}}
@php
    $signInShown = request()->routeIs('portal.security.signIn', 'portal.security.password*', 'portal.security.signInAddress*', 'portal.secondFactors.*', 'portal.security.passkeys.*');
    $sessionsShown = request()->routeIs('portal.security');
@endphp
<nav class="mh-tabs" aria-label="Sign-in and security" data-testid="securityTabs">
    <a href="{{ route('portal.security.signIn') }}" data-mh-target="{{ \App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity::PARTS }}" @if ($signInShown) aria-current="page" @endif>How you sign in</a>
    <a href="{{ route('portal.security') }}" data-mh-target="{{ \App\Http\Controllers\Portal\Security\ShowSecurity::LISTS }}" @if ($sessionsShown) aria-current="page" @endif>Where you are signed in</a>
    <a href="{{ $sessionsShown ? '#tokensTitle' : route('portal.security').'#tokensTitle' }}">Personal access tokens</a>
</nav>
