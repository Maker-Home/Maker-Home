{{--
    The step after the first factor (docs/design.md SEC-2, SEC-59, SEC-61, D117): the person gives their
    second factor in one of the ways they have set up. A passkey's challenge is in its form's
    data-options attribute, for the pages' one script, which puts the browser's answer in the form and
    sends it; with scripts off, the form says that a passkey needs them and the other ways do not. A
    person whose passkeys were all made at another address, where they alone work, is told so. Under
    the forms the person who has lost their factor is told what they can do, and in a sign-in can drop it
    and start again.
--}}
@extends('signIn.layout')

@section('title', $title)

@section('content')
    <p>{{ $intro }}</p>
    @if ($action !== null)
        <p data-testid="reauthentication-action"><strong>{{ $action }}</strong></p>
        @if ($records !== [])
            <p>For: @foreach ($records as $record)<code>{{ $record }}</code>@if (! $loop->last), @endif @endforeach</p>
        @endif
    @endif
    @if (in_array('passkeyOrSecurityKey', $ways, true))
        <section aria-labelledby="with-passkey">
            <h2 id="with-passkey">With your passkey or security key</h2>
            <form method="post" action="{{ $base }}/passkey" data-passkey="get" data-options="{{ $passkeyOptions }}">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <input type="hidden" name="answer" value="">
                <p role="alert" data-passkey-problem hidden></p>
                <noscript><p data-testid="passkey-needs-script">A passkey or security key needs JavaScript enabled in this browser. A code from an authenticator app or a recovery code works without them.</p></noscript>
                <p><button type="submit">Use your passkey or security key</button></p>
            </form>
        </section>
    @endif
    @if ($elsewhere)
        <p data-testid="passkeyElsewhere">Your passkey or security key was created on the sign-in pages at another address, and works only there. Use a recovery code here, or sign in where you created it.</p>
    @endif
    @if (in_array('authenticatorCode', $ways, true))
        <section aria-labelledby="with-code">
            <h2 id="with-code">With a code from your authenticator app</h2>
            <form method="post" action="{{ $base }}/code">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <p>
                    <label for="second-factor-code">The code your app shows now</label>
                    <input id="second-factor-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required maxlength="64">
                </p>
                <p><button type="submit">Continue</button></p>
            </form>
        </section>
    @endif
    @if (in_array('recoveryCode', $ways, true))
        <section aria-labelledby="with-recovery-code">
            <h2 id="with-recovery-code">With a recovery code</h2>
            <p>Use one of the recovery codes you were given when you set up your second factor. Each works once.</p>
            <form method="post" action="{{ $base }}/recoveryCode">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <p>
                    <label for="recovery-code">Recovery code</label>
                    <input id="recovery-code" name="code" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" required maxlength="64">
                </p>
                <p><button type="submit">Continue</button></p>
            </form>
        </section>
    @endif
    <section aria-labelledby="lost-factor">
        <h2 id="lost-factor">Lost your second factor?</h2>
        <p data-testid="lost-factor">Use one of your recovery codes if you have them. If you have none, ask an admin of the organization to reset your second factor.</p>
        @if ($startAgain)
            <form method="post" action="{{ $startAgainAddress }}">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <p><button type="submit">Stop and sign in again</button></p>
            </form>
        @endif
    </section>
    @if ($passkeyOptions !== null)
        <script src="{{ $passkeyScript }}" defer></script>
    @endif
@endsection
