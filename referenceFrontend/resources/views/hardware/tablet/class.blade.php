{{--
    A check-in tablet pointed at a class (App\Http\Controllers\Hardware\Tablet\ShowTabletClass,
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
    The field is always drawn empty: the code is kept nowhere. "Or type your name" (#tabletSearch): one
    field, whose form public/assets/hardware/tablet.js sends as the person types, asking parts.js to
    redraw the matches and the answer from it, and the matches under it ($matches, #tabletMatches):
    nothing where fewer than three letters were typed, each match a large button with the name alone, or
    that no one registered has that name, or the server's refusal. The matches are drawn empty by
    parts.js MATCHES_SECONDS after their last drawing (data-mh-good-for and its empty template).

    A check-in, by a scan or by a name, redraws the answer, the scan panel, and the name's field and its
    matches, emptied (ShowTabletClass::ANSWERED).

    Last, "Not here for {class}?" with the link "Sign an agreement" ($agreements), the class's own
    screen to sign what the tablet's place asks, which the browser loads whole.
--}}
@use('App\Enums\ScanTone')
@use('App\Http\Controllers\Hardware\Tablet\ShowTabletClass')
@use('App\Services\Events\RosterActions')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Hardware\TabletWords')
@php
    $alert = $answer === null ? null : match ($answer['tone']) {
        ScanTone::Accepted => 'alert-success',
        ScanTone::Warning => 'alert-warning',
        ScanTone::Refused => 'alert-danger',
    };
@endphp
<x-layouts.page :title="TabletWords::TITLE" :site-name="$siteName" width="reading" kiosk>
    <x-slot:scripts>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        <script src="/assets/hardware/tablet.js?v={{ (int) filemtime(public_path('assets/hardware/tablet.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="py-3" data-testid="tablet">
        <h1 class="display-6 mb-2" data-testid="tabletTitle">{{ $title ?? TabletWords::TITLE }}</h1>
        <div id="tabletStatus" class="mb-3" data-mh-part data-mh-read-again="{{ $readAgain }}" data-mh-good-for="{{ ShowTabletClass::STALE_SECONDS }}" data-testid="tabletStatus">
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
        </div>
        <template data-mh-stale-for="tabletStatus"><p class="h3">{{ TabletWords::STALE }}</p></template>

        <div id="tabletAnswer" data-mh-part @if ($answer !== null) data-mh-good-for="{{ $answer['seconds'] }}" @endif aria-live="polite" data-testid="tabletAnswer">
            @if ($answer !== null)
                <div class="alert {{ $alert }} mb-3" data-testid="tabletAnswerLine">
                    <p class="h2 mb-0"><x-icon :name="$answer['tone']->icon()" /> <span class="visually-hidden">{{ $answer['tone']->word() }}:</span> {{ $answer['words'] }}</p>
                    @if ($signAction !== null)
                        <form method="post" action="{{ $signAction }}" class="mt-3" data-mh-page data-testid="tabletSignForm">
                            @csrf
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $signKey }}">
                            <button type="submit" class="btn btn-primary btn-lg w-100" data-testid="tabletSign">{{ TabletWords::sign($answer['title'] ?? null) }}</button>
                        </form>
                    @endif
                </div>
            @endif
        </div>
        <template data-mh-stale-for="tabletAnswer"></template>

        <div id="tabletScan" class="mb-4" data-mh-part>
            <h2 class="h3 mb-2" id="tabletScanTitle">{{ TabletWords::SCAN }}</h2>
            <div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
                <x-scan-panel id="scan" testid="scanPanel">
                    <video playsinline muted data-mh-scan-video></video>
                </x-scan-panel>
                <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> The camera could not be opened. Scan with the scanner or type your name.</template>
            </div>
            <form method="post" action="{{ $scanAction }}" id="scanForm" data-mh-target="{{ \App\Http\Controllers\Hardware\Tablet\ShowTabletClass::ANSWERED }}" data-testid="tabletScanForm">
                @csrf
                <label class="form-label" for="tabletCode">{{ TabletWords::SCAN_FIELD }}</label>
                <input class="form-control form-control-lg" type="text" id="tabletCode" name="{{ RosterActions::CREDENTIAL }}" value="" autocomplete="off" autocapitalize="off" spellcheck="false" autofocus>
            </form>
        </div>

        <div id="tabletSearch" data-mh-part>
            <form method="post" action="{{ $searchAction }}" id="tabletSearchForm" role="search" data-mh-target="tabletMatches" data-mh-tablet-search data-testid="tabletSearchForm">
                @csrf
                <h2 class="h3 mb-2"><label for="tabletName">{{ TabletWords::TYPE }}</label></h2>
                <input class="form-control form-control-lg" type="text" id="tabletName" name="{{ ShowTabletClass::NAME_FIELD }}" value="" maxlength="{{ ShowTabletClass::LONGEST_NAME }}" autocomplete="off" spellcheck="false">
            </form>
        </div>
        <div id="tabletMatches" class="mt-3" data-mh-part data-mh-good-for="{{ ShowTabletClass::MATCHES_SECONDS }}" aria-live="polite" data-testid="tabletMatches">
            @if ($matches instanceof ShownRefusal)
                <x-refusal :refusal="$matches" />
            @elseif ($matches === [])
                <p class="h3" data-testid="tabletNoMatch">{{ TabletWords::NO_MATCH }}</p>
            @elseif (is_array($matches))
                @foreach ($matches as $match)
                    <form method="post" action="{{ $match['action'] }}" class="mb-2" data-mh-target="{{ \App\Http\Controllers\Hardware\Tablet\ShowTabletClass::ANSWERED }}" data-testid="tabletMatch">
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $match['key'] }}">
                        <button type="submit" class="btn btn-outline-primary btn-lg w-100" id="tabletMatch-{{ $match['id'] }}">{{ $match['name'] }}</button>
                    </form>
                @endforeach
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
