{{--
    The set-up page (App\Http\Controllers\Hardware\ShowSetUp, docs/design.md HW-4, HW-13): a page of its
    own on the page shell, with no menu, open to anyone. Where $setUpAs is not null this browser already
    keeps a key, and the page says which hardware it is set up as, with a link to the hardware's page, and
    draws no form. Otherwise one field, the key ($field, of the form #scanForm), and Set up, and above them
    the camera's scan panel, drawn hidden for public/assets/portal/scan.js to show where the browser can
    open a camera: a code it reads is put into the field and the form is sent. What is sent may be the key
    alone or the key, one space and the server's address, as the Hardware page's QR code holds it. The
    form leads to another page, so it is a page (data-mh-page). A refusal ($faults, of the form $form) is
    drawn beside the field in the server's words, and the field is always drawn empty: the key is a secret
    and is never put back.
--}}
@use('App\Enums\ScanTone')
@use('App\Support\Hardware\PresenceWords')
@php
    $refused = $faults->refusalFor($form);
    $keyFault = $faults->fieldFor($form, $field);
@endphp
<x-layouts.page :title="PresenceWords::SET_UP_TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="PresenceWords::SET_UP_TITLE" />
    <section class="card" aria-labelledby="hardwareSetUpTitle" data-testid="hardwareSetUp">
        <div class="card-header"><h2 class="card-title" id="hardwareSetUpTitle">{{ PresenceWords::SET_UP_TITLE }}</h2></div>
        <div class="card-body">
            @if ($setUpAs !== null)
                <p data-testid="hardwareAlreadySetUp">{{ PresenceWords::alreadySetUp($setUpAs) }}</p>
                <p class="mb-0"><a href="{{ route('hardware.show') }}" data-testid="hardwarePageLink">{{ PresenceWords::HARDWARE_TITLE }}</a></p>
            @else
                @if ($refused !== null)
                    <x-refusal :refusal="$refused" />
                @endif
                <div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
                    <x-scan-panel id="scan" testid="scanPanel">
                        <video playsinline muted data-mh-scan-video></video>
                    </x-scan-panel>
                    <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> The camera could not be opened. Paste the key instead.</template>
                </div>
                <form method="post" action="{{ route('hardware.setUp.send') }}" id="scanForm" novalidate data-mh-page data-testid="hardwareSetUpForm">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label" for="hardwareSetUpKey">{{ PresenceWords::KEY_LABEL }}</label>
                        <input type="text" @class(['form-control', 'font-monospace', 'is-invalid' => $keyFault !== null]) id="hardwareSetUpKey" name="{{ $field }}"
                               value="" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="512" required
                               aria-describedby="hardwareSetUpKeyHint{{ $keyFault !== null ? ' hardwareSetUpKeyError' : '' }}"
                               @if ($keyFault !== null) aria-invalid="true" @endif data-testid="hardwareSetUpKey">
                        <div class="form-hint" id="hardwareSetUpKeyHint">{{ PresenceWords::KEY_HINT }}</div>
                        @if ($keyFault !== null)
                            <div class="invalid-feedback" id="hardwareSetUpKeyError">{{ $keyFault }}</div>
                        @endif
                    </div>
                    <button type="submit" class="btn btn-primary" data-testid="hardwareSetUpSend">{{ PresenceWords::SET_UP }}</button>
                </form>
            @endif
        </div>
    </section>
</x-layouts.page>
