{{--
    The strip of tabs the person's sign-in and security pages share, so each leads to the other: how they
    sign in (/portal/security/sign-in, with the pages that change the password and the sign-in address, and
    the steps that add a second factor and show new recovery codes, under it), and where they are signed in,
    with their phones and their personal tokens (/portal/security). The account menu's "Sign-in and
    security" is the one way into them (docs/design.md SEC-2, POR-16). It is the kit's strip of tabs
    (<x-tabs>) and holds nothing of the person. A tab switches in place (public/assets/parts.js): each page
    draws its header as the part tabHead, since the two differ, marks what is under the strip with
    <x-tab-panel>, and loads the same scripts. The tab of the page the person is on is the one marked, and
    a page under How you sign in marks that tab.
--}}
@php
    $signInShown = request()->routeIs('portal.security.signIn', 'portal.security.password*', 'portal.security.signInAddress*', 'portal.secondFactors.*', 'portal.security.passkeys.*');
    $sessionsShown = request()->routeIs('portal.security');
@endphp
<x-tabs label="Sign-in and security" :tabs="['portal.security.signIn' => 'How you sign in', 'portal.security' => 'Where you are signed in']"
        :current="$signInShown ? 'portal.security.signIn' : ($sessionsShown ? 'portal.security' : '')" class="mb-3" data-testid="securityTabs" />
