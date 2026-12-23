{{--
    The set-up page of a browser that is to be hardware, open to anyone: one field for the key ($field, of
    the form #scanForm) and Set up, with the camera's scan panel above them where the browser can open a
    camera (HW-4, HW-13). Where $setUpAs is not null the browser already keeps a key, and the page says
    which hardware it is set up as and draws no form. A refusal ($faults, of the form $form) is drawn beside
    the field in the server's words, and the field is always drawn empty, since the key is a secret.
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
                    <x-feature::sessions.scan-panel id="scan" testid="scanPanel">
                        <video playsinline muted data-mh-scan-video></video>
                    </x-feature::sessions.scan-panel>
                    <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> The camera could not be opened. Paste the key instead.</template>
                </div>
                <form method="post" action="{{ route('hardware.setUp.send') }}" id="scanForm" novalidate data-mh-page data-testid="hardwareSetUpForm">
                    @csrf
                    <x-field id="hardwareSetUpKey" :field="$field" :label="PresenceWords::KEY_LABEL" value="" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="512" required class="font-monospace"
                             :error="$keyFault" :hint="PresenceWords::KEY_HINT" testid="hardwareSetUpKey" />
                    <x-button variant="primary" testid="hardwareSetUpSend">{{ PresenceWords::SET_UP }}</x-button>
                </form>
            @endif
        </div>
    </section>
</x-layouts.page>
