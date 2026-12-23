{{--
    Sign an agreement at a check-in tablet, for the person at the door: the heartbeat line that reads the
    page again every $readAgain seconds (#tabletStatus), with the server's words where it refused ($refusal)
    and that the tablet takes no signatures where its key may not make a request ($takesSignatures), the
    answer of the last scan ($answer), the scan panel whose field is always drawn empty, and that a person
    with no badge or pass asks an admin (HW-11, HW-12, AGR-5). At a tablet pointed at a session ($back),
    Back goes to the session's screen, and the page sends it by itself with nothing typed, pressed or
    touched.
--}}
@use('App\Enums\ScanTone')
@use('App\Http\Controllers\Hardware\Tablet\ShowTablet')
@use('App\Http\Controllers\Hardware\Tablet\ShowTabletAgreements')
@use('App\Http\Controllers\Hardware\Tablet\ShowTabletSession')
@use('App\Services\Sessions\RosterActions')
@use('App\Support\Hardware\TabletWords')
<x-layouts.page :title="TabletWords::SIGN_AN_AGREEMENT" :site-name="$siteName" :organization-logo="$organizationLogo" width="reading" kiosk>
    @if ($takesSignatures)
        <x-slot:scripts>
            <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <div class="py-3" data-testid="tabletSign">
        <x-page-header :title="TabletWords::SIGN_AN_AGREEMENT" data-testid="tabletTitle" />
        <div id="tabletStatus" class="mb-3" data-mh-part data-mh-read-again="{{ $readAgain }}" data-mh-good-for="{{ ShowTabletSession::STALE_SECONDS }}" data-testid="tabletStatus">
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @elseif (! $takesSignatures)
                <p class="h3" data-testid="tabletNoSignatures">{{ TabletWords::NO_SIGNATURES }}</p>
            @endif
        </div>
        <template data-mh-stale-for="tabletStatus"><p class="h3">{{ TabletWords::SIGNING_STALE }}</p></template>

        <div id="tabletAnswer" data-mh-part @if ($answer !== null) data-mh-good-for="{{ $answer['seconds'] }}" @endif aria-live="polite" data-testid="tabletAnswer">
            @if ($answer !== null)
                <x-alert :tone="$answer['tone']->tone()" class="mb-3" data-testid="tabletAnswerLine">
                    <p class="h2 mb-0"><x-icon :name="$answer['tone']->icon()" /> <span class="visually-hidden">{{ $answer['tone']->word() }}:</span> {{ $answer['words'] }}</p>
                </x-alert>
            @endif
        </div>
        <template data-mh-stale-for="tabletAnswer"></template>

        <div id="tabletScan" class="mb-4" data-mh-part>
            <h2 class="h3 mb-2" id="tabletScanTitle">{{ TabletWords::SCAN }}</h2>
            @if ($takesSignatures)
                <div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-close-on-send data-mh-scan-idle="{{ ShowTablet::CAMERA_IDLE_SECONDS }}" data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
                    <x-feature::sessions.scan-panel id="scan" testid="scanPanel">
                        <video playsinline muted data-mh-scan-video></video>
                    </x-feature::sessions.scan-panel>
                    <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> {{ TabletWords::NO_CAMERA }}</template>
                </div>
            @endif
            <form method="post" action="{{ $scanAction }}" id="scanForm" data-mh-target="{{ \App\Http\Controllers\Hardware\Tablet\ShowTablet::ANSWERED }}" data-testid="tabletScanForm">
                @csrf
                <x-field :field="RosterActions::CREDENTIAL" id="tabletCode" :label="TabletWords::SCAN_FIELD" value="" class="form-control-lg" autocomplete="off" autocapitalize="off" spellcheck="false" :autofocus="$takesSignatures" :disabled="! $takesSignatures" />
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
