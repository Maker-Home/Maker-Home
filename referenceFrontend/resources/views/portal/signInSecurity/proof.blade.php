{{--
    The fresh proof inside a portal security form (App\Services\Portal\SecurityForms): the ways
    `beginFreshProof` answered, drawn as the dialog draws them, so the form's one post gives the proof
    beside its change (App\Support\Portal\ProofAnswer reads it). The proof's id and the ways go back with
    the form. The password, where it is a way, is typed in the field of the password in use, and that field
    is drawn beside the other ways only where the server asks it. $form is the form's name, $proof the
    proof, $button what the form's own button says. A passkey is answered by its own button, which the
    script public/assets/passkey.js presses for the browser's passkey; every other way works with no
    script. The form that emails a link is apart from this one (portal.signInSecurity.proofLink).
--}}
@use('App\Support\Portal\ProofAnswer')
@php
    $ways = array_map(static fn (\App\ApiClient\ProofWay|string $way): string => $way instanceof \App\ApiClient\ProofWay ? $way->value : $way, $proof->ways);
    $offers = static fn (string $way): bool => in_array($way, $ways, true);
    $typed = $offers('password') || $offers('authenticatorCode') || $offers('recoveryCode') || $offers('emailedLink');
    $passkey = $offers('passkeyOrSecurityKey') && $proof->passkeyOptions !== null;
    $answerFault = $faults->fieldFor($form, ProofAnswer::FIELDS['passkeyOrSecurityKey']);
    $numberAddress = filter_var(request()->getHost(), FILTER_VALIDATE_IP) !== false;
@endphp
<input type="hidden" name="{{ ProofAnswer::PROOF_FIELD }}" value="{{ $proof->id }}">
@foreach ($ways as $way)
    <input type="hidden" name="{{ ProofAnswer::WAYS_FIELD }}[]" value="{{ $way }}">
@endforeach
<h2 class="h3 mt-4">Confirm it is you</h2>
@if ($offers('password'))
    <section class="mb-3" aria-labelledby="{{ $form }}-withPassword">
        <h3 class="h4" id="{{ $form }}-withPassword">With your password</h3>
        @include('portal.signInSecurity.secretField', ['field' => ProofAnswer::PASSWORD_IN_USE_FIELD, 'label' => 'Password in use', 'autocomplete' => 'current-password', 'hint' => 'The password you sign in with now.'])
    </section>
@elseif ($proof->passwordInUse)
    @include('portal.signInSecurity.secretField', ['field' => ProofAnswer::PASSWORD_IN_USE_FIELD, 'label' => 'Password in use', 'autocomplete' => 'current-password', 'hint' => 'The password you sign in with now, as well as one of the ways below.'])
@endif
@if ($offers('authenticatorCode'))
    <section class="mb-3" aria-labelledby="{{ $form }}-withCode">
        <h3 class="h4" id="{{ $form }}-withCode">With a code from your authenticator app</h3>
        @include('portal.signInSecurity.secretField', ['field' => ProofAnswer::FIELDS['authenticatorCode'], 'label' => 'The code your app shows now', 'type' => 'text', 'autocomplete' => 'one-time-code', 'inputmode' => 'numeric'])
    </section>
@endif
@if ($offers('recoveryCode'))
    <section class="mb-3" aria-labelledby="{{ $form }}-withRecoveryCode">
        <h3 class="h4" id="{{ $form }}-withRecoveryCode">With a recovery code</h3>
        @include('portal.signInSecurity.secretField', ['field' => ProofAnswer::FIELDS['recoveryCode'], 'label' => 'Recovery code', 'type' => 'text'])
        @if ($proof->elsewhere)
            <p class="form-hint" data-testid="passkeyElsewhere">Your passkey was made on the sign-in pages at another address and works only there. Use a recovery code here, then make a passkey on this site.</p>
        @endif
    </section>
@elseif ($proof->elsewhere)
    <p data-testid="passkeyElsewhere">Your passkey was made on the sign-in pages at another address and works only there.</p>
@endif
@if ($ways === [])
    <p data-testid="noWayHere">There is no way to confirm it is you on this site. Sign out, sign in again and come back to this page.</p>
@endif
@if ($offers('emailedLink') && ! $offers('password'))
    <p class="form-hint">Once you have pressed Confirm on the page the emailed link opens, send the change here.</p>
@endif
<p class="form-hint">Send this form by <x-moment :at="$proof->expiresAt" />. After that, open this page again.</p>
@if ($typed || ! $passkey)
    <button type="submit" class="btn btn-primary">{{ $button }}</button>
@endif
@if ($passkey)
    <section class="mt-4" aria-labelledby="{{ $form }}-withPasskey">
        <h3 class="h4" id="{{ $form }}-withPasskey">With your passkey or security key</h3>
        <input type="hidden" name="{{ ProofAnswer::FIELDS['passkeyOrSecurityKey'] }}" value="">
        @if ($numberAddress)
            <p class="form-hint">A passkey does not work where this site is reached by a number address. Reach it by its name, or use another way.</p>
        @endif
        @if ($answerFault !== null)
            <div class="text-danger mb-2" role="alert">{{ $answerFault }}</div>
        @endif
        <div class="text-danger mb-2" role="alert" data-mh-passkey-problem hidden></div>
        <button type="submit" class="btn btn-outline-primary" name="{{ ProofAnswer::WAY_FIELD }}" value="passkeyOrSecurityKey" data-mh-passkey-button>Use your passkey</button>
    </section>
@endif
