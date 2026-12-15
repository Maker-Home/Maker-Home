{{--
    A person's second factors (docs/design.md SEC-2, SEC-21, SEC-59): what is set up, a way to set up
    another, to remove one and to make new recovery codes. A person with no second factor proves each
    change with the password in use, or with an emailed link pressed in this browser; one with a second
    factor gives it first, on the step's page. While a first-party frontend signs people in, a passkey
    made here works only here, and the page says so beside its button.
--}}
@extends('signIn.layout')

@section('title', 'Your second factor')

@section('content')
    @if ($forRole)
        <p data-testid="role-needs-second-factor"><strong>You have a role. Your admin access starts once you set up a second factor.</strong></p>
    @endif
    @if ($forTeaching)
        <p data-testid="teaching-needs-second-factor"><strong>You teach a class. Taking its attendance starts once you set up a second factor.</strong></p>
    @endif
    @if (! $setUp)
        <p>A second factor is a code from an authenticator app on your phone, or a passkey or security key. Once you set one up, you verify with it each time you sign in.</p>
    @else
        <p>You verify with your second factor each time you sign in, and before a change here.</p>
    @endif
    @if ($authenticators !== [])
        <section aria-labelledby="your-apps">
            <h2 id="your-apps">Authenticator apps</h2>
            <ul>
                @foreach ($authenticators as $authenticator)
                    <li data-testid="authenticator">
                        {{ $authenticator->name }}, set up on {{ $authenticator->created_at->format('j F Y') }}
                        <form method="post" action="/signIn/security/secondFactor/authenticators/{{ $authenticator->public_id }}/remove">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <button type="submit">Remove {{ $authenticator->name }}</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    @if ($passkeys !== [])
        <section aria-labelledby="your-passkeys">
            <h2 id="your-passkeys">Passkeys and security keys</h2>
            <ul>
                @foreach ($passkeys as $passkey)
                    <li data-testid="passkey">
                        {{ $passkey->name }}, registered on {{ $passkey->created_at->format('j F Y') }}@if ($passkey->last_used_at !== null), last used on {{ $passkey->last_used_at->format('j F Y') }}@endif
                        @unless ($passkey->signsIn())
                            <span data-testid="passkey-second-factor-only">This one works as a second factor only. A passkey you add now signs you in by itself.</span>
                        @endunless
                        <form method="post" action="/signIn/security/secondFactor/passkeys/{{ $passkey->public_id }}/remove">
                            <input type="hidden" name="_token" value="{{ csrf_token() }}">
                            <button type="submit">Remove {{ $passkey->name }}</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    <section aria-labelledby="add-one">
        <h2 id="add-one">{{ $setUp ? 'Add another' : 'Set one up' }}</h2>
        @if (! $setUp && $linkProven)
            <p data-testid="link-proven">The link you opened confirms it is you, for one change here.</p>
        @elseif (! $setUp)
            <p>Type your password to set one up, or get a link by email instead.</p>
            <form method="post" action="/signIn/security/link">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <input type="hidden" name="change" value="secondFactor">
                <p><button type="submit">Email me a link instead</button></p>
            </form>
        @endif
        <form method="post" action="/signIn/security/secondFactor/authenticator">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            @if (! $setUp && ! $linkProven)
                <p>
                    <label for="authenticator-password">Current password</label>
                    <input id="authenticator-password" name="currentPassword" type="password" autocomplete="current-password" required>
                </p>
            @endif
            <p><button type="submit">Set up an authenticator app</button></p>
        </form>
        @if ($passkeyHereOnly)
            <p data-testid="passkey-here-only">A passkey or security key registered on these pages works only on these pages. To use one where you sign in on the site, sign in there and add it on the site's own security pages.</p>
        @endif
        <form method="post" action="/signIn/security/secondFactor/passkey">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            @if (! $setUp && ! $linkProven)
                <p>
                    <label for="passkey-password">Current password</label>
                    <input id="passkey-password" name="currentPassword" type="password" autocomplete="current-password" required>
                </p>
            @endif
            <p><button type="submit">Register a passkey or security key</button></p>
        </form>
    </section>
    @if ($setUp)
        <section aria-labelledby="recovery-codes">
            <h2 id="recovery-codes">Recovery codes</h2>
            <p data-testid="unused-recovery-codes">You have {{ $unusedRecoveryCodes }} unused {{ $unusedRecoveryCodes === 1 ? 'code' : 'codes' }}. New codes replace them all.</p>
            <form method="post" action="/signIn/security/secondFactor/recoveryCodes">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <p><button type="submit">Generate new recovery codes</button></p>
            </form>
        </section>
    @endif
    <p><a href="/signIn/security">Back to sign-in and security</a></p>
@endsection
