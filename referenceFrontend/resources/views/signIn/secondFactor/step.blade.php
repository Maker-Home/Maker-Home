{{--
    The step after the first factor (App\Services\SignIn\SecondFactorStepPage): one form for each way the
    step offered, in the order it offered them, each sending its way and the answer to
    App\Http\Controllers\SignIn\SecondFactor\AnswerSecondFactorStep. A passkey's form carries the
    challenge's options for the frontend's passkey script, which puts the browser's answer in the form and
    sends it; with scripts off it says that a passkey needs them, and on a number address that a browser
    refuses passkeys there. A person whose passkeys were all made at another address is told so beside
    the recovery code. No field is ever drawn with a value: after a refusal the page is drawn again
    empty, with the server's words above the forms.
--}}
@php
    $wayValues = array_map(static fn (\App\ApiClient\AuthenticationWay $way): string => $way->value, $ways);
    $title = \App\Support\SignIn\ConfirmHeading::for($ways);
@endphp
<x-layouts.public :title="$title" width="reading">
    @if ($passkeyOptions !== null)
        <x-slot:scripts>
            <script src="/assets/passkey.js?v={{ (int) filemtime(public_path('assets/passkey.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $title }}</h1>
    </div>
    <div class="row row-cards" data-testid="secondFactorStep">
        <div class="col-12">
            @if ($step === 'link')
                <p>Before this link continues, verify with your second factor, in one of the ways you set up.</p>
            @else
                <p>Your password was right. Now verify with your second factor, in one of the ways you set up.</p>
            @endif
            @if ($refused !== null)
                <div class="alert alert-danger" role="alert" data-testid="secondFactorError" data-code="{{ $refused->code }}">
                    <h2 class="alert-title h4">{{ $refused->message }}</h2>
                    @if ($refused->fields !== [])
                        <ul class="mb-0">
                            @foreach ($refused->fields as $fieldMessage)
                                <li>{{ $fieldMessage }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        </div>
        @foreach ($ways as $way)
            <div class="col-12">
                @switch($way)
                    @case(\App\ApiClient\AuthenticationWay::PasskeyOrSecurityKey)
                        <section class="card" aria-labelledby="withPasskey">
                            <div class="card-header"><h2 class="card-title" id="withPasskey">With your passkey or security key</h2></div>
                            <div class="card-body">
                                @if ($passkeysNotHere)
                                    <p class="mb-0" data-testid="passkeysNotHere">A browser does not use a passkey or security key on a page reached by an IP address. Open this site by its name, or use another way.</p>
                                @else
                                    <form method="post" action="{{ route('signIn.secondFactor.answer') }}" data-mh-passkey="get" data-mh-passkey-options="{{ $passkeyOptions }}">
                                        @csrf
                                        <input type="hidden" name="step" value="{{ $step }}">
                                        <input type="hidden" name="way" value="{{ $way->value }}">
                                        <input type="hidden" name="answer" value="">
                                        <p class="text-danger" role="alert" data-mh-passkey-problem hidden></p>
                                        <noscript><p>A passkey or security key needs JavaScript enabled in this browser. A code from an authenticator app or a recovery code works without them.</p></noscript>
                                        <button type="submit" class="btn btn-primary">Use your passkey</button>
                                    </form>
                                @endif
                            </div>
                        </section>
                        @break
                    @case(\App\ApiClient\AuthenticationWay::AuthenticatorCode)
                        <section class="card" aria-labelledby="withCode">
                            <div class="card-header"><h2 class="card-title" id="withCode">With a code from your authenticator app</h2></div>
                            <div class="card-body">
                                <form method="post" action="{{ route('signIn.secondFactor.answer') }}" data-mh-page>
                                    @csrf
                                    <input type="hidden" name="step" value="{{ $step }}">
                                    <input type="hidden" name="way" value="{{ $way->value }}">
                                    <div class="mb-3">
                                        <label class="form-label" for="secondFactorCode">The code your app shows now</label>
                                        <input class="form-control" id="secondFactorCode" name="answer" type="text" inputmode="numeric" autocomplete="one-time-code" required maxlength="64">
                                    </div>
                                    <button type="submit" class="btn btn-primary">Continue</button>
                                </form>
                            </div>
                        </section>
                        @break
                    @case(\App\ApiClient\AuthenticationWay::RecoveryCode)
                        <section class="card" aria-labelledby="withRecoveryCode">
                            <div class="card-header"><h2 class="card-title" id="withRecoveryCode">With a recovery code</h2></div>
                            <div class="card-body">
                                @if ($elsewhere)
                                    <p data-testid="passkeyElsewhere">Your passkey or security key was created on the sign-in pages at another address, and works only there. Use a recovery code here, or sign in where you created it.</p>
                                @endif
                                <p>Use one of the recovery codes you were given when you set up your second factor. Each works once.</p>
                                <form method="post" action="{{ route('signIn.secondFactor.answer') }}" data-mh-page>
                                    @csrf
                                    <input type="hidden" name="step" value="{{ $step }}">
                                    <input type="hidden" name="way" value="{{ $way->value }}">
                                    <div class="mb-3">
                                        <label class="form-label" for="recoveryCode">Recovery code</label>
                                        <input class="form-control" id="recoveryCode" name="answer" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" required maxlength="64">
                                    </div>
                                    <button type="submit" class="btn btn-primary">Continue</button>
                                </form>
                            </div>
                        </section>
                        @break
                @endswitch
            </div>
        @endforeach
        @if ($elsewhere && ! in_array('recoveryCode', $wayValues, true))
            <div class="col-12">
                <p data-testid="passkeyElsewhere">Your passkey or security key was created on the sign-in pages at another address, and works only there. Sign in where you created it, or use a recovery code if you have one.</p>
            </div>
        @endif
        <div class="col-12">
            <section class="card" aria-labelledby="lostFactor">
                <div class="card-header"><h2 class="card-title" id="lostFactor">Lost your second factor?</h2></div>
                <div class="card-body">
                    <p>Use one of your recovery codes if you have them. If you have none, ask an admin of the organization to reset your second factor.</p>
                    <a class="btn btn-outline-secondary" href="{{ $startAgain }}">Start again</a>
                </div>
            </section>
        </div>
    </div>
</x-layouts.public>
