{{--
    The reauthentication inside a portal security form (App\Services\Portal\SecurityForms): the ways
    `beginReauthentication` answered, drawn as the dialog draws them, so the form's one post gives the reauthentication
    beside its change (App\Support\Portal\ReauthenticationAnswer reads it). The reauthentication's id and the ways go back with
    the form. The password, where it is a way, is typed in the field of the password in use, and that field
    is drawn beside the other ways only where the server asks it. $form is the form's name, $reauthentication the
    reauthentication, $button what the form's own button says. A passkey is answered by its own button, which the
    script public/assets/passkey.js presses for the browser's passkey; every other way works with no
    script. The form that emails a link is apart from this one (portal.signInSecurity.reauthenticationLink).
--}}
@use('App\Support\Portal\ReauthenticationAnswer')
@php
    $ways = array_map(static fn (\App\ApiClient\AuthenticationWay|string $way): string => $way instanceof \App\ApiClient\AuthenticationWay ? $way->value : $way, $reauthentication->ways);
    $offers = static fn (string $way): bool => in_array($way, $ways, true);
    $typed = $offers('password') || $offers('authenticatorCode') || $offers('recoveryCode') || $offers('emailedLink');
    $passkey = $offers('passkeyOrSecurityKey') && $reauthentication->passkeyOptions !== null;
    $answerFault = $faults->fieldFor($form, ReauthenticationAnswer::FIELDS['passkeyOrSecurityKey']);
    $numberAddress = filter_var(request()->getHost(), FILTER_VALIDATE_IP) !== false;
@endphp
<input type="hidden" name="{{ ReauthenticationAnswer::REAUTHENTICATION_FIELD }}" value="{{ $reauthentication->id }}">
@foreach ($ways as $way)
    <input type="hidden" name="{{ ReauthenticationAnswer::WAYS_FIELD }}[]" value="{{ $way }}">
@endforeach
<h2 class="h3 mt-4">Confirm it is you</h2>
@if ($offers('password'))
    <section class="mb-3" aria-labelledby="{{ $form }}-withPassword">
        <h3 class="h4" id="{{ $form }}-withPassword">With your password</h3>
        @include('portal.signInSecurity.secretField', ['field' => ReauthenticationAnswer::PASSWORD_IN_USE_FIELD, 'label' => 'Current password', 'autocomplete' => 'current-password', 'hint' => 'The password you sign in with now.'])
    </section>
@elseif ($reauthentication->passwordInUse)
    @include('portal.signInSecurity.secretField', ['field' => ReauthenticationAnswer::PASSWORD_IN_USE_FIELD, 'label' => 'Current password', 'autocomplete' => 'current-password', 'hint' => 'Your current password is needed as well as one of the ways below.'])
@endif
@if ($offers('authenticatorCode'))
    <section class="mb-3" aria-labelledby="{{ $form }}-withCode">
        <h3 class="h4" id="{{ $form }}-withCode">With a code from your authenticator app</h3>
        @include('portal.signInSecurity.secretField', ['field' => ReauthenticationAnswer::FIELDS['authenticatorCode'], 'label' => 'The code your app shows now', 'type' => 'text', 'autocomplete' => 'one-time-code', 'inputmode' => 'numeric'])
    </section>
@endif
@if ($offers('recoveryCode'))
    <section class="mb-3" aria-labelledby="{{ $form }}-withRecoveryCode">
        <h3 class="h4" id="{{ $form }}-withRecoveryCode">With a recovery code</h3>
        @include('portal.signInSecurity.secretField', ['field' => ReauthenticationAnswer::FIELDS['recoveryCode'], 'label' => 'Recovery code', 'type' => 'text'])
        @if ($reauthentication->elsewhere)
            <p class="form-hint" data-testid="passkeyElsewhere">Your passkey was created on another site and only works there. Use a recovery code here, then add a passkey on this site.</p>
        @endif
    </section>
@elseif ($reauthentication->elsewhere)
    <p data-testid="passkeyElsewhere">Your passkey was created on another site and only works there.</p>
@endif
@if ($ways === [])
    <p data-testid="noWayHere">There is no way to confirm it is you on this site. Sign out, sign in again and come back to this page.</p>
@endif
@if ($offers('emailedLink') && ! $offers('password'))
    <p class="form-hint">After you press Confirm from the emailed link, make your change here.</p>
@endif
<p class="form-hint">Finish by <x-moment :at="$reauthentication->expiresAt" />. After that, reload this page and start again.</p>
@if ($typed || ! $passkey)
    <button type="submit" class="btn btn-primary">{{ $button }}</button>
@endif
@if ($passkey)
    <section class="mt-4" aria-labelledby="{{ $form }}-withPasskey">
        <h3 class="h4" id="{{ $form }}-withPasskey">With your passkey or security key</h3>
        <input type="hidden" name="{{ ReauthenticationAnswer::FIELDS['passkeyOrSecurityKey'] }}" value="">
        @if ($numberAddress)
            <p class="form-hint">Passkeys do not work when a site is opened by its IP address, as now. Open the site by its name, or use another way.</p>
        @endif
        @if ($answerFault !== null)
            <div class="text-danger mb-2" role="alert">{{ $answerFault }}</div>
        @endif
        <div class="text-danger mb-2" role="alert" data-mh-passkey-problem hidden></div>
        <button type="submit" class="btn btn-outline-primary" name="{{ ReauthenticationAnswer::WAY_FIELD }}" value="passkeyOrSecurityKey" data-mh-passkey-button>Use your passkey</button>
    </section>
@endif
