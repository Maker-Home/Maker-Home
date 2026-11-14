{{--
    Setting up an authenticator app (App\Http\Controllers\Portal\SecondFactors\BeginAuthenticatorSetUp,
    ShowAuthenticatorConfirm): the new secret, as a QR code drawn as an image and as text to type in, on
    the page that answers the press that began the set-up and never again, and the form that confirms the
    app with the first code it makes. Drawn again after a refused code, the page has no secret ($secret
    null) and says to type the code the app shows now, or to begin again. The code field is always empty.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $form = \App\Http\Controllers\Portal\SecondFactors\ConfirmAuthenticatorSetUp::FORM;
    $nameFault = $faults->fieldFor($form, 'name');
    $codeFault = $faults->fieldFor($form, 'code');
@endphp
<x-layouts.portal title="Add an authenticator app">
    <div class="page-header d-print-none">
        <h1 class="page-title">Add an authenticator app</h1>
    </div>
    <section class="card" aria-labelledby="setUpTitle">
        <div class="card-header"><h2 class="card-title" id="setUpTitle">Put this key into your app</h2></div>
        <div class="card-body">
            @if ($secret !== null)
                <p>Scan this code with your authenticator app, or type the key under it into the app.</p>
                <p><img class="img-fluid" src="{{ $qrCode }}" alt="QR code of the key" data-testid="authenticatorQr"></p>
                <label class="form-label" for="authenticatorSecret">The key</label>
                <input type="text" class="form-control font-monospace mb-2" id="authenticatorSecret" value="{{ $secret }}" readonly autocomplete="off" spellcheck="false" data-testid="authenticatorSecret">
                <div class="alert alert-warning" role="status">Keep this key to yourself. It is shown this once. Confirm the app by {{ $moments->show($expiresAt) }}.</div>
            @else
                <p data-testid="secretShownOnce">The key was shown once, when you began. Type the code your app shows now. If you did not put the key into your app, <a href="{{ route('portal.secondFactors') }}">begin again</a>.</p>
            @endif
            @if ($faults->refusalFor($form) !== null)
                <x-refusal :refusal="$faults->refusalFor($form)" />
            @endif
            <form method="post" action="{{ route('portal.secondFactors.confirm') }}" novalidate data-testid="confirmAuthenticatorForm">
                @csrf
                <input type="hidden" name="setUpId" value="{{ $setUpId }}">
                <div class="mb-3">
                    <label class="form-label" for="authenticatorName">What to call it, such as the phone it is on</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $nameFault !== null]) id="authenticatorName" name="name"
                           value="{{ $faults->form === $form ? old('name', '') : '' }}" maxlength="100" autocomplete="off"
                           @if ($nameFault !== null) aria-invalid="true" aria-describedby="authenticatorNameError" @endif>
                    @if ($nameFault !== null)
                        <div class="invalid-feedback" id="authenticatorNameError">{{ $nameFault }}</div>
                    @endif
                </div>
                <div class="mb-3">
                    <label class="form-label" for="authenticatorCode">The code your app shows now</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $codeFault !== null]) id="authenticatorCode" name="code"
                           value="" inputmode="numeric" autocomplete="one-time-code" maxlength="64"
                           @if ($codeFault !== null) aria-invalid="true" aria-describedby="authenticatorCodeError" @endif>
                    @if ($codeFault !== null)
                        <div class="invalid-feedback" id="authenticatorCodeError">{{ $codeFault }}</div>
                    @endif
                </div>
                <button type="submit" class="btn btn-primary">Confirm and set it up</button>
            </form>
            <p class="mt-3 mb-0"><a href="{{ route('portal.secondFactors') }}">Not now</a></p>
        </div>
    </section>
</x-layouts.portal>
