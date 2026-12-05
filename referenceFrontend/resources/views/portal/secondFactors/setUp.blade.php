{{--
    Setting up an authenticator app (App\Http\Controllers\Portal\SecondFactors\BeginAuthenticatorSetUp,
    ShowAuthenticatorConfirm): the new secret, as a QR code drawn as an image and as text to type in, on
    the page that answers the press that began the set-up and never again, and the form that confirms the
    app with the first code it makes. Drawn again after a refused code, the page has no secret ($secret
    null) and says to type the code the app shows now, or to begin again. The code field is always empty.
    The form's answer shows the new recovery codes once, so it is marked data-mh-shown-once and is always a
    page of its own. Start again and Not now go back to How you sign in.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $form = \App\Http\Controllers\Portal\SecondFactors\ConfirmAuthenticatorSetUp::FORM;
    $codeFault = $faults->fieldFor($form, 'code');
@endphp
<x-layouts.portal title="Add an authenticator app" width="reading">
    <x-page-header title="Add an authenticator app" />
    <section class="card" aria-labelledby="setUpTitle">
        <div class="card-header"><h2 class="card-title" id="setUpTitle">Add this setup key to your app</h2></div>
        <div class="card-body">
            @if ($secret !== null)
                <p>Scan this code with your authenticator app, or type the setup key under it into the app.</p>
                <p><img class="img-fluid" src="{{ $qrCode }}" alt="QR code to scan with your authenticator app" data-testid="authenticatorQr"></p>
                <label class="form-label" for="authenticatorSecret">Setup key</label>
                <input type="text" class="form-control font-monospace mb-2" id="authenticatorSecret" value="{{ $secret }}" readonly autocomplete="off" spellcheck="false" data-testid="authenticatorSecret">
                <x-alert tone="warning">Keep this setup key to yourself. It is shown only once. Enter a code from the app by {{ $moments->show($expiresAt) }} to finish.</x-alert>
            @else
                <p data-testid="secretShownOnce">The setup key was shown only once. Type the code your app shows now. If you did not add the key to your app, <a href="{{ route('portal.security.signIn') }}">start again</a>.</p>
            @endif
            @if ($faults->refusalFor($form) !== null)
                <x-refusal :refusal="$faults->refusalFor($form)" />
            @endif
            <form method="post" action="{{ route('portal.secondFactors.confirm') }}" novalidate data-mh-shown-once data-testid="confirmAuthenticatorForm">
                @csrf
                <input type="hidden" name="setUpId" value="{{ $setUpId }}">
                <x-field :form="$form" :faults="$faults" field="name" id="authenticatorName" label="What to call it, such as the phone it is on" width="medium" maxlength="100" autocomplete="off" />
                <x-field field="code" id="authenticatorCode" label="The code your app shows now" width="medium" value="" inputmode="numeric" autocomplete="one-time-code" maxlength="64" :error="$codeFault" />
                <x-button variant="primary">Confirm and set it up</x-button>
            </form>
            <p class="mt-3 mb-0"><a href="{{ route('portal.security.signIn') }}">Not now</a></p>
        </div>
    </section>
</x-layouts.portal>
