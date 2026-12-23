{{--
    A check-in tablet pointed at a session, for the person at the door: the session's title and nothing of
    its people, the heartbeat line that reads the page again every $readAgain seconds (#tabletStatus), the
    answer of the last press ($answer), the scan panel whose field is always drawn empty, the name's
    combobox that asks this page from the third letter and whose matches ($matches) are large buttons with
    the name alone, and a way to the session's Sign an agreement ($agreements) (HW-11, EVT-9). A check-in
    redraws the answer, the scan panel and the name's field with its matches, emptied.
--}}
@use('App\Enums\ScanTone')
@use('App\Http\Controllers\Hardware\Tablet\ShowTabletSession')
@use('App\Services\Sessions\RosterActions')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Hardware\TabletWords')
<x-layouts.page :title="TabletWords::TITLE" :site-name="$siteName" :organization-logo="$organizationLogo" width="reading" kiosk>
    <x-slot:scripts>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        <script src="/assets/hardware/tablet.js?v={{ (int) filemtime(public_path('assets/hardware/tablet.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="py-3" data-testid="tablet">
        <x-page-header :title="$title ?? TabletWords::TITLE" data-testid="tabletTitle" />
        <div id="tabletStatus" class="mb-3" data-mh-part data-mh-read-again="{{ $readAgain }}" data-mh-good-for="{{ ShowTabletSession::STALE_SECONDS }}" data-testid="tabletStatus">
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
        </div>
        <template data-mh-stale-for="tabletStatus"><p class="h3">{{ TabletWords::STALE }}</p></template>

        <div id="tabletAnswer" data-mh-part @if ($answer !== null) data-mh-good-for="{{ $answer['seconds'] }}" @endif aria-live="polite" data-testid="tabletAnswer">
            @if ($answer !== null)
                <x-alert :tone="$answer['tone']->tone()" class="mb-3" data-testid="tabletAnswerLine">
                    <p class="h2 mb-0"><x-icon :name="$answer['tone']->icon()" /> <span class="visually-hidden">{{ $answer['tone']->word() }}:</span> {{ $answer['words'] }}</p>
                    @if ($signAction !== null)
                        <form method="post" action="{{ $signAction }}" class="mt-3" data-mh-page data-testid="tabletSignForm">
                            @csrf
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $signKey }}">
                            <x-button variant="primary" testid="tabletSign" class="btn-lg w-100">{{ TabletWords::sign($answer['title'] ?? null) }}</x-button>
                        </form>
                    @endif
                </x-alert>
            @endif
        </div>
        <template data-mh-stale-for="tabletAnswer"></template>

        <div id="tabletScan" class="mb-4" data-mh-part>
            <h2 class="h3 mb-2" id="tabletScanTitle">{{ TabletWords::SCAN }}</h2>
            <div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
                <x-feature::sessions.scan-panel id="scan" testid="scanPanel">
                    <video playsinline muted data-mh-scan-video></video>
                </x-feature::sessions.scan-panel>
                <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> The camera could not be opened. Scan with the scanner or type your name.</template>
            </div>
            <form method="post" action="{{ $scanAction }}" id="scanForm" data-mh-target="{{ \App\Http\Controllers\Hardware\Tablet\ShowTabletSession::ANSWERED }}" data-testid="tabletScanForm">
                @csrf
                <x-field :field="RosterActions::CREDENTIAL" id="tabletCode" :label="TabletWords::SCAN_FIELD" value="" class="form-control-lg" autocomplete="off" autocapitalize="off" spellcheck="false" autofocus />
            </form>
        </div>

        <div id="tabletSearch" data-mh-part>
            <h2 class="h3 mb-2" aria-hidden="true">{{ TabletWords::TYPE }}</h2>
            <x-combobox :source="route('hardware.tablet.search', ['sessionId' => $sessionId])" :label="TabletWords::TYPE" hide-label method="post" :fewest="ShowTabletSession::FEWEST_LETTERS" large id="tablet" data-mh-target="tabletMatches" data-testid="tabletSearchForm" />
        </div>
        <div id="tabletMatches" class="mt-3" data-mh-part data-mh-good-for="{{ ShowTabletSession::MATCHES_SECONDS }}" aria-live="polite" data-testid="tabletMatches">
            @if ($matches instanceof ShownRefusal)
                <x-combobox.rows :refusal="$matches" />
            @elseif (is_array($matches))
                <x-combobox.rows :none="TabletWords::NO_MATCH">
                    @foreach ($matches as $match)
                        <x-combobox.row :id="$match['id']" :name="$match['name']" :named="false" testid="tabletMatch">
                            <form method="post" action="{{ $match['action'] }}" data-mh-target="{{ \App\Http\Controllers\Hardware\Tablet\ShowTabletSession::ANSWERED }}">
                                @csrf
                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $match['key'] }}">
                                <x-button class="btn-lg w-100" id="tabletMatch-{{ $match['id'] }}">{{ $match['name'] }}</x-button>
                            </form>
                        </x-combobox.row>
                    @endforeach
                </x-combobox.rows>
            @endif
        </div>
        <template data-mh-stale-for="tabletMatches"></template>

        <p class="h4 mt-4 mb-0" data-testid="tabletNotHere">
            @if ($title !== null)
                {{ TabletWords::notHereFor($title) }}
            @endif
            <a href="{{ $agreements }}" data-testid="tabletAgreements">{{ TabletWords::SIGN_AN_AGREEMENT }}</a>
        </p>
    </div>
</x-layouts.page>
