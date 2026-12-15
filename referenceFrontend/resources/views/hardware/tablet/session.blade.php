{{--
    A check-in tablet pointed at a class (App\Http\Controllers\Hardware\Tablet\ShowTabletSession,
    docs/design.md HW-11, EVT-9): a screen of its own on the page shell as a kiosk, with no menu and
    nothing a touch could follow away from check-in. The class's title ($title) as the heading, and
    nothing of its people. Under it the line that reads the page again every $readAgain seconds, the
    tablet's heartbeat (#tabletStatus): empty while the server answers, the server's words where it
    refused ($refusal), and that check-in is not working once nothing was answered for STALE_SECONDS.

    The answer of the last press ($answer, #tabletAnswer), in the scan panel's tones, cleared by
    public/assets/parts.js after its seconds (data-mh-good-for and its empty template); a check-in that
    waits to sign has Sign and the title of the first document left ($answer['title']), a page of its
    own ($signAction).

    "Scan your badge or pass" (#tabletScan): the scan panel with the camera's view, drawn hidden for
    public/assets/portal/scan.js to show where the browser can open a camera, and the scan's form
    (#scanForm), whose one field a desk scanner types into, and which the camera's code is put into too.
    The field is always drawn empty: the code is kept nowhere. "Or type your name" (#tabletSearch): the
    kit's combobox (<x-combobox>) in its large size, which asks this page by POST from the third letter as
    the person types and shows the matches in its list, and with script off sends the name by POST, so it
    is in no address either way; public/assets/hardware/tablet.js empties it 30 seconds after the last key
    and clears the answer at the first. The matches ($matches, #tabletMatches), the rows the combobox
    reads and, with script off, the matches under the box: nothing where fewer than three letters were
    typed, each match a large button with the name alone, or that no one registered has that name, or the
    server's refusal. The matches are drawn empty by parts.js MATCHES_SECONDS after their last drawing
    (data-mh-good-for and its empty template).

    A check-in, by a scan or by a name, redraws the answer, the scan panel, and the name's field and its
    matches, emptied (ShowTabletSession::ANSWERED).

    Last, "Not here for {class}?" with the link "Sign an agreement" ($agreements), the class's own
    screen to sign what the tablet's place asks, which the browser loads whole.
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
