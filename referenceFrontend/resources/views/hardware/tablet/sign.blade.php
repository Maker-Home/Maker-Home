{{--
    "Sign an agreement" at a check-in tablet (App\Http\Controllers\Hardware\Tablet\ShowTablet,
    ShowTabletAgreements, docs/design.md HW-11, HW-12, AGR-5): a screen of its own on the page shell as a
    kiosk, with no menu and nothing a touch could follow away, and nothing of anyone. The heading, then
    the line that reads the page again every $readAgain seconds, the tablet's heartbeat (#tabletStatus):
    empty while the server answers, the server's words where it refused ($refusal), that the tablet takes
    no signatures where its key may not make a request to sign ($takesSignatures), and that signing is
    not working once nothing was answered for ShowTabletClass::STALE_SECONDS.

    The answer of the last scan ($answer, #tabletAnswer), in the scan panel's tones, cleared by
    public/assets/parts.js after its seconds (data-mh-good-for and its empty template).

    "Scan your badge or pass" (#tabletScan): the scan panel with the camera's view, drawn hidden for
    public/assets/portal/scan.js to show where the browser can open a camera, and the scan's form
    (#scanForm), whose one field a desk scanner types into, and which the camera's code is put into too.
    The field is always drawn empty: the code is kept nowhere. A scan redraws the answer and the scan
    panel (ShowTablet::ANSWERED), or opens the signing page, which the kit loads whole. Where the tablet
    takes no signatures, the field is drawn disabled and no camera is drawn. An opened camera is
    released when a scan is sent and after ShowTablet::CAMERA_IDLE_SECONDS untouched. Under it, that a person with
    no badge or pass asks an admin.

    At a tablet pointed at a class ($back), "Back to {class}" goes to the class's screen: a form of its
    own the page sends by itself after ShowTabletAgreements::IDLE_SECONDS with nothing typed, pressed or
    touched (data-mh-idle-send), so the tablet goes back to its class.
--}}
@use('App\Enums\ScanTone')
@use('App\Http\Controllers\Hardware\Tablet\ShowTablet')
@use('App\Http\Controllers\Hardware\Tablet\ShowTabletAgreements')
@use('App\Http\Controllers\Hardware\Tablet\ShowTabletClass')
@use('App\Services\Events\RosterActions')
@use('App\Support\Hardware\TabletWords')
@php
    $alert = $answer === null ? null : match ($answer['tone']) {
        ScanTone::Accepted => 'alert-success',
        ScanTone::Warning => 'alert-warning',
        ScanTone::Refused => 'alert-danger',
    };
@endphp
<x-layouts.page :title="TabletWords::SIGN_AN_AGREEMENT" :site-name="$siteName" width="reading" kiosk>
    @if ($takesSignatures)
        <x-slot:scripts>
            <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <div class="py-3" data-testid="tabletSign">
        <h1 class="display-6 mb-2" data-testid="tabletTitle">{{ TabletWords::SIGN_AN_AGREEMENT }}</h1>
        <div id="tabletStatus" class="mb-3" data-mh-part data-mh-read-again="{{ $readAgain }}" data-mh-good-for="{{ ShowTabletClass::STALE_SECONDS }}" data-testid="tabletStatus">
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @elseif (! $takesSignatures)
                <p class="h3" data-testid="tabletNoSignatures">{{ TabletWords::NO_SIGNATURES }}</p>
            @endif
        </div>
        <template data-mh-stale-for="tabletStatus"><p class="h3">{{ TabletWords::SIGNING_STALE }}</p></template>

        <div id="tabletAnswer" data-mh-part @if ($answer !== null) data-mh-good-for="{{ $answer['seconds'] }}" @endif aria-live="polite" data-testid="tabletAnswer">
            @if ($answer !== null)
                <div class="alert {{ $alert }} mb-3" data-testid="tabletAnswerLine">
                    <p class="h2 mb-0"><x-icon :name="$answer['tone']->icon()" /> <span class="visually-hidden">{{ $answer['tone']->word() }}:</span> {{ $answer['words'] }}</p>
                </div>
            @endif
        </div>
        <template data-mh-stale-for="tabletAnswer"></template>

        <div id="tabletScan" class="mb-4" data-mh-part>
            <h2 class="h3 mb-2" id="tabletScanTitle">{{ TabletWords::SCAN }}</h2>
            @if ($takesSignatures)
                <div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-close-on-send data-mh-scan-idle="{{ ShowTablet::CAMERA_IDLE_SECONDS }}" data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
                    <x-scan-panel id="scan" testid="scanPanel">
                        <video playsinline muted data-mh-scan-video></video>
                    </x-scan-panel>
                    <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> {{ TabletWords::NO_CAMERA }}</template>
                </div>
            @endif
            <form method="post" action="{{ $scanAction }}" id="scanForm" data-mh-target="{{ \App\Http\Controllers\Hardware\Tablet\ShowTablet::ANSWERED }}" data-testid="tabletScanForm">
                @csrf
                <label class="form-label" for="tabletCode">{{ TabletWords::SCAN_FIELD }}</label>
                <input class="form-control form-control-lg" type="text" id="tabletCode" name="{{ RosterActions::CREDENTIAL }}" value="" autocomplete="off" autocapitalize="off" spellcheck="false" @if ($takesSignatures) autofocus @else disabled @endif>
            </form>
            <p class="h4 text-secondary mt-3 mb-0" data-testid="tabletNoBadge">{{ TabletWords::NO_BADGE }}</p>
        </div>

        @if ($back !== null)
            <form method="get" action="{{ $back['action'] }}" data-mh-page data-mh-idle-send="{{ ShowTabletAgreements::IDLE_SECONDS }}" data-testid="tabletBack">
                <button type="submit" class="btn btn-outline-secondary btn-lg w-100">{{ TabletWords::backTo($back['title']) }}</button>
            </form>
        @endif
    </div>
</x-layouts.page>
