{{--
    The step after the first factor (App\Services\SignIn\SecondFactorStepPage): "Verify it's you", one card.
    It says what it is for: finishing signing in, or, for a link, that the link continues once the second
    factor is given. Where the person has a passkey here, Use your passkey comes first, then "or"; then the
    one code field, for a code from an authenticator app, and Continue. A person with no authenticator app
    sees the passkey and the links alone. Where the person's passkeys were all made at another address, or
    the page was reached by an IP address, where a browser refuses passkeys, the page says so where the
    passkey would be.

    Under the form stand two links. Use a recovery code swaps the code's form for the recovery code's, with
    Back to the code and Lost your second factor? under it; Lost your second factor? opens, under the card,
    the card that says what to do, with Start again. Each is a link to this page with the query that draws
    it so (`way=recoveryCode`, `lost=1`), and names the parts it redraws, the card (secondFactorCard) and
    the lost factor's (secondFactorLost), so with scripts on it acts in place (public/assets/parts.js) and
    with scripts off it is the page drawn so. The card holds the passkey's form, so a redraw brings the
    new challenge the page was drawn with. A refused recovery code is drawn with its form open again.

    Each form sends its way and the answer to App\Http\Controllers\SignIn\SecondFactor\AnswerSecondFactorStep.
    A passkey's form carries the challenge's options for the frontend's passkey script, which puts the
    browser's answer in the form and sends it; with scripts off it says that a passkey needs them. No field
    is ever drawn with a value: after a refusal the page is drawn again empty, with the server's words
    above the card.

    While a challenge plugin is on, the card draws the check once above its ways (<x-feature::signIn.check>),
    each way's form sends its answer (<x-feature::signIn.challenge-field>), and each way's button waits for
    it.
--}}
@php
    $wayValues = array_map(static fn (\App\ApiClient\AuthenticationWay $way): string => $way->value, $ways);
    $passkey = in_array('passkeyOrSecurityKey', $wayValues, true);
    $code = in_array('authenticatorCode', $wayValues, true);
    $recovery = in_array('recoveryCode', $wayValues, true);
    $parts = 'secondFactorCard secondFactorLost';
    $check = app(\App\Services\SignIn\SignInChallenges::class)->forPage(request());
    $lostQuery = $recoveryOpen ? ['way' => 'recoveryCode', 'lost' => '1'] : ['lost' => '1'];
@endphp
<x-layouts.public title="Verify it's you" width="reading">
    @if ($passkeyOptions !== null)
        <x-slot:scripts>
            <script src="/assets/passkey.js?v={{ (int) filemtime(public_path('assets/passkey.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header title="Verify it's you" />
    <div data-testid="secondFactorStep">
        @if ($refused !== null)
            <x-alert tone="danger" :title="$refused->message" data-testid="secondFactorError" data-code="{{ $refused->code }}">
                @if ($refused->fields !== [])
                    <ul class="mb-0">
                        @foreach ($refused->fields as $fieldMessage)
                            <li>{{ $fieldMessage }}</li>
                        @endforeach
                    </ul>
                @endif
            </x-alert>
        @endif
        <div class="card" id="secondFactorCard" data-mh-part data-testid="secondFactorCard">
            <div class="card-body">
                <x-feature::signIn.check :check="$check" press="Continue" />
                @if ($recoveryOpen)
                    @if ($elsewhere && ! $passkey && ! $code)
                        <p data-testid="passkeyElsewhere">Your passkey or security key was created on the sign-in pages at another address, and works only there. Use a recovery code here, or sign in where you created it.</p>
                    @endif
                    <p class="text-secondary">Use one of the recovery codes you were given when you set up your second factor. Each works once.</p>
                    <form method="post" action="{{ route('signIn.secondFactor.answer') }}" data-mh-page data-testid="recoveryCodeForm">
                        @csrf
                        <input type="hidden" name="step" value="{{ $step }}">
                        <input type="hidden" name="way" value="recoveryCode">
                        <x-field id="recoveryCode" field="answer" label="Recovery code" width="long" autocomplete="off" autocapitalize="off" spellcheck="false" required maxlength="64" />
                        <x-feature::signIn.challenge-field :check="$check" />
                        <x-button class="w-100" :disabled="$check->asked" :data-mh-challenge-send="$check->challenge?->challengeId">Continue</x-button>
                    </form>
                    <div class="d-flex flex-wrap justify-content-between gap-2 mt-3">
                        @if ($passkey || $code)
                            <a href="{{ $address([]) }}" data-mh-target="{{ $parts }}" data-testid="backToCode">Back to the code</a>
                        @endif
                        <a href="{{ $address($lostQuery) }}" data-mh-target="{{ $parts }}" data-testid="lostFactorLink">Lost your second factor?</a>
                    </div>
                @else
                    <p class="text-secondary">{{ $step === 'link' ? 'Before this link continues, verify with your second factor.' : 'Finish signing in with your second factor.' }}</p>
                    @if ($passkey)
                        @if ($passkeysNotHere)
                            <p data-testid="passkeysNotHere">A browser does not use a passkey or security key on a page reached by an IP address. Open this site by its name, or use another way.</p>
                        @else
                            <form method="post" action="{{ route('signIn.secondFactor.answer') }}" data-mh-passkey="get" data-mh-passkey-options="{{ $passkeyOptions }}" data-testid="passkeyForm">
                                @csrf
                                <input type="hidden" name="step" value="{{ $step }}">
                                <input type="hidden" name="way" value="passkeyOrSecurityKey">
                                <input type="hidden" name="answer" value="">
                                <x-feature::signIn.challenge-field :check="$check" />
                                <p class="text-danger" role="alert" data-mh-passkey-problem hidden></p>
                                <noscript><p>A passkey or security key needs JavaScript enabled in this browser. A code from an authenticator app or a recovery code works without them.</p></noscript>
                                <x-button variant="primary" icon="key" class="w-100" :disabled="$check->asked" :data-mh-challenge-send="$check->challenge?->challengeId">Use your passkey</x-button>
                            </form>
                        @endif
                    @elseif ($elsewhere)
                        <p data-testid="passkeyElsewhere">Your passkey or security key was created on the sign-in pages at another address, and works only there. Sign in where you created it, or use a recovery code if you have one.</p>
                    @endif
                    @if ($code)
                        @if ($passkey || $elsewhere)
                            <div class="hr-text">or</div>
                        @endif
                        <form method="post" action="{{ route('signIn.secondFactor.answer') }}" data-mh-page data-testid="codeForm">
                            @csrf
                            <input type="hidden" name="step" value="{{ $step }}">
                            <input type="hidden" name="way" value="authenticatorCode">
                            <x-field id="secondFactorCode" field="answer" label="Code from your authenticator app" width="long" inputmode="numeric" autocomplete="one-time-code" autofocus required maxlength="64" />
                            <x-feature::signIn.challenge-field :check="$check" />
                            <x-button class="w-100" :disabled="$check->asked" :data-mh-challenge-send="$check->challenge?->challengeId">Continue</x-button>
                        </form>
                    @endif
                    <div class="d-flex flex-wrap justify-content-between gap-2 mt-3">
                        @if ($recovery)
                            <a href="{{ $address(['way' => 'recoveryCode']) }}" data-mh-target="{{ $parts }}" data-testid="useRecoveryCode">Use a recovery code</a>
                        @endif
                        <a href="{{ $address($lostQuery) }}" data-mh-target="{{ $parts }}" data-testid="lostFactorLink">Lost your second factor?</a>
                    </div>
                @endif
            </div>
        </div>
        <div id="secondFactorLost" data-mh-part data-testid="secondFactorLost">
            @if ($lostOpen)
                <section class="card mt-3" aria-labelledby="lostFactor" data-mh-reveal data-testid="lostFactor">
                    <div class="card-body">
                        <h2 class="card-title" id="lostFactor">Lost your second factor?</h2>
                        <p>Use one of your recovery codes if you have them. If you have none, ask an admin of the organization to reset your second factor.</p>
                        <x-button :href="$startAgain">Start again</x-button>
                    </div>
                </section>
            @endif
        </div>
    </div>
</x-layouts.public>
