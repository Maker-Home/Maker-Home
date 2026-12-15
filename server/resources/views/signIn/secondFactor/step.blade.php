{{--
    The step after the first factor (docs/design.md SEC-2, SEC-59, SEC-61, D117): "Verify it's you". The
    page says what it is for; a reauthentication or a change says above the form what is about to be
    done. Where the person has a passkey here, Use your passkey comes first, then "or"; then the one code
    field, for a code from an authenticator app, and Continue. A person with no authenticator app sees the
    passkey and the links alone. Where the person's passkeys were all made at another address, where they
    alone work, the page says so where the passkey would be.

    Under the form stand two links. Use a recovery code swaps the code's form for the recovery code's in
    place, with Back to the code and Lost your second factor? under it; Lost your second factor? opens,
    under the card, the card that says what to do, with Start again where the step offers it. Each swap is
    the address's fragment, which the pages' stylesheet reads (:target), so it needs no script and loads
    no page; a wrong recovery code comes back to the page at its fragment, the recovery code's form open.
    A person whose only way is a recovery code is shown its form first.

    A passkey's challenge is in its form's data-options attribute, for the pages' one script, which puts
    the browser's answer in the form and sends it; with scripts off, the form says that a passkey needs
    them and the other ways do not.

    At a sign-in's step and a link's, while a step of signing in asks a check of the caller (SEC-15), the
    page draws it once above the ways (signIn.challenge), every form of a way sends its answer, and each
    way's button is switched off until the check answers.
--}}
@extends('signIn.layout')

@section('title', $title)

@php
    $passkey = in_array('passkeyOrSecurityKey', $ways, true);
    $code = in_array('authenticatorCode', $ways, true);
    $recovery = in_array('recoveryCode', $ways, true);
    $recoveryFirst = $recovery && ! $passkey && ! $code;
@endphp

@section('content')
    <div class="mh-step{{ $recoveryFirst ? ' mh-step--recovery-first' : '' }}" data-testid="second-factor-step">
        @if ($action !== null)
            <p>{{ $intro }}</p>
            <p data-testid="reauthentication-action"><strong>{{ $action }}</strong></p>
            @if ($records !== [])
                <p>For: @foreach ($records as $record)<code>{{ $record }}</code>@if (! $loop->last), @endif @endforeach</p>
            @endif
        @endif
        @include('signIn.challenge')
        <div class="mh-step-code" id="code" data-testid="code-way">
            @if ($action === null)
                <p class="mh-sign-in-muted">{{ $intro }}</p>
            @endif
            @if ($passkey)
                <form method="post" action="{{ $base }}/passkey" data-passkey="get" data-options="{{ $passkeyOptions }}">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <input type="hidden" name="answer" value="">
                    @include('signIn.challengeField')
                    <p role="alert" data-passkey-problem hidden></p>
                    <noscript><p data-testid="passkey-needs-script">A passkey or security key needs JavaScript enabled in this browser. A code from an authenticator app or a recovery code works without them.</p></noscript>
                    <p><button type="submit" @if (($challenge ?? null) !== null) disabled data-mh-challenge-send @endif>Use your passkey</button></p>
                </form>
            @endif
            @if ($elsewhere && ! $recoveryFirst)
                <p data-testid="passkeyElsewhere">Your passkey or security key was created on the sign-in pages at another address, and works only there. Use a recovery code here, or sign in where you created it.</p>
            @endif
            @if ($code)
                @if ($passkey || $elsewhere)
                    <p class="mh-sign-in-or" aria-hidden="true">or</p>
                @endif
                <form method="post" action="{{ $base }}/code">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <p>
                        <label for="second-factor-code">Code from your authenticator app</label>
                        <input id="second-factor-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" autofocus required maxlength="64">
                    </p>
                    @include('signIn.challengeField')
                    <p><button type="submit" class="mh-sign-in-secondary" @if (($challenge ?? null) !== null) disabled data-mh-challenge-send @endif>Continue</button></p>
                </form>
            @endif
            <p class="mh-sign-in-links">
                @if ($recovery)
                    <a href="#recoveryCode" data-testid="use-recovery-code">Use a recovery code</a>
                @endif
                <a href="#lost" data-testid="lost-factor-link">Lost your second factor?</a>
            </p>
        </div>
        @if ($recovery)
            <div class="mh-step-recovery" id="recoveryCode" data-testid="recovery-way">
                @if ($recoveryFirst && $action === null)
                    <p class="mh-sign-in-muted">{{ $intro }}</p>
                @endif
                @if ($recoveryFirst)
                    @if ($elsewhere)
                        <p data-testid="passkeyElsewhere">Your passkey or security key was created on the sign-in pages at another address, and works only there. Use a recovery code here, or sign in where you created it.</p>
                    @endif
                @endif
                <p class="mh-sign-in-muted">Use one of the recovery codes you were given when you set up your second factor. Each works once.</p>
                <form method="post" action="{{ $base }}/recoveryCode">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <p>
                        <label for="recovery-code">Recovery code</label>
                        <input id="recovery-code" name="code" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" required maxlength="64">
                    </p>
                    @include('signIn.challengeField')
                    <p><button type="submit" class="mh-sign-in-secondary" @if (($challenge ?? null) !== null) disabled data-mh-challenge-send @endif>Continue</button></p>
                </form>
                <p class="mh-sign-in-links">
                    @if (! $recoveryFirst)
                        <a href="#code" data-testid="back-to-code">Back to the code</a>
                    @endif
                    <a href="#lostAfterRecovery" data-testid="lost-factor-link-recovery">Lost your second factor?</a>
                </p>
            </div>
        @endif
        <section class="mh-step-lost" id="lost" aria-labelledby="lost-factor">
            <span id="lostAfterRecovery"></span>
            <h2 id="lost-factor">Lost your second factor?</h2>
            <p data-testid="lost-factor">Use one of your recovery codes if you have them. If you have none, ask an admin of the organization to reset your second factor.</p>
            @if ($startAgain)
                <form method="post" action="{{ $startAgainAddress }}">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <p><button type="submit" class="mh-sign-in-secondary">Start again</button></p>
                </form>
            @endif
        </section>
    </div>
    @if ($passkeyOptions !== null)
        <script src="{{ $passkeyScript }}" defer></script>
    @endif
@endsection
