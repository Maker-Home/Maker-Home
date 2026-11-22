{{--
    The account menu, under the person's round mark in the header: who they are, their own pages, their
    sign-in and security, and signing out (docs/design.md SEC-2, POR-16). It is a <details> element, so it
    opens with script off; assets/menu.js closes it on Escape or a press elsewhere.

    `name` and `email` are the person as readPerson answers them; a page that reads nothing from the API
    gives neither, and the menu then says "Signed in". `photoVersion` is given where the read of who is
    calling says the person has a picture (App\Services\Admin\CurrentPerson::photoVersion()): the mark
    then draws their picture from their own address (App\Http\Controllers\Portal\Profile\ShowOwnPhoto),
    with empty alt text since the name stands beside it, and otherwise their initials, or the icon of a
    person where the name gives none. The slot holds the person's own entries, each an
    <x-menu.entry> (Profile, and the entries the member's menu places here). Sign-in and security is always
    there, as the one way to those pages, then the site's theme (<x-theme-choice>), and signing out is the
    form with the forgery token, marked so
    what the portal keeps on the device is forgotten (assets/signOut.js). The offline page draws no
    account menu. `testid` is the menu's test id, another only for a sample on the component page.
--}}
@props(['name' => null, 'email' => null, 'photoVersion' => null, 'open' => false, 'testid' => 'accountMenu'])
@php
    $initials = \App\Support\Kit\AccountMark::initials($name);
    $shownName = $name !== null && trim($name) !== '' ? $name : null;
@endphp
<details {{ $attributes->class(['mh-account']) }} data-testid="{{ $testid }}" @if ($open) open @endif>
    <summary>
        <span class="mh-account__mark" aria-hidden="true">
            @if ($photoVersion !== null)
                <img class="mh-account__photo" src="{{ route('portal.profile.photo', [\App\Http\Controllers\Portal\Profile\ShowOwnPhoto::VERSION => $photoVersion]) }}" alt="" width="34" height="34" data-testid="accountPhoto">
            @elseif ($initials !== '')
                {{ $initials }}
            @else
                <x-icon name="user" />
            @endif
        </span>
        <span class="mh-account__name">{{ $shownName ?? 'Signed in' }}</span>
        <span class="visually-hidden">Your account</span>
        <x-icon name="chevron-down" />
    </summary>
    <div class="mh-account__menu">
        <div class="mh-account__who" data-testid="signedIn">
            @if ($shownName !== null)
                <span class="mh-account__who-name">{{ $shownName }}</span>
                @if ($email !== null && $email !== '')
                    <span class="mh-account__who-email">{{ $email }}</span>
                @endif
            @else
                <span class="mh-account__who-name">Signed in</span>
            @endif
        </div>
        <div class="mh-account__entries">
            {{ $slot }}
            <a class="nav-link" href="{{ route('signIn.security') }}" data-testid="signInAndSecurity"><span class="nav-link-title">Sign-in and security</span></a>
        </div>
        <x-theme-choice />
        <form method="post" action="{{ route('signOut') }}" class="mh-account__out" data-mh-sign-out>
            @csrf
            <button type="submit" class="btn btn-outline-secondary w-100">
                <x-icon name="logout" />
                Sign out
            </button>
        </form>
    </div>
</details>
