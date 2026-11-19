{{--
    The roster's parts (App\Http\Controllers\Kit\ShowRosterParts), in the member's layout, with sample
    words: the scan panel (<x-scan-panel>) closed, open with a stand-in for the camera's view, open
    under an answer in each of its three tones, and with its button sending a form of the page to $send; the code panel (<x-code-panel>) in each of its four
    states, open with a stand-in for the code, its buttons sending the page's own forms to $send; then the roster (<x-roster>) with a row in each state,
    with a photo, marked a no-show, late or left early, with marks that can no longer be changed, and
    arrived while the waiver is not signed, with the ID check needed and done, and checked in with
    guests, none of them here, some, and all.
    The panel's button opens nothing and nothing reads a code. Each row's forms send to $send, which
    keeps nothing and comes back here.
    $arrived is the sample moment of a check-in, $photo a sample photo's address and $photoSize its width
    and height, $components the component page in the member's layout.

    Under the samples, the teaching card's live scan panel (portal.teaching.scanPanel) with its script,
    public/assets/portal/scan.js: $scan's form sends a code to the kit's own address, which answers as the
    card does to a code accepted, and the panel shows that answer.
--}}
<x-layouts.portal title="Roster parts" width="reading">
    <x-slot:scripts>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Roster parts" :back="$components" back-label="Components">
        The scan panel, the code panel and the roster's row, in each of their states.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="scanPartsTitle" data-testid="scanParts">
        <h2 class="mh-kit-part__title" id="scanPartsTitle">The scan panel</h2>
        <p class="mh-kit-part__line">The camera's view and what reads a code come with the page that uses it.</p>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Closed, before the first scan</h3>
                <x-scan-panel id="sampleScanClosed" testid="sampleScanClosed" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, before the first scan</h3>
                <x-scan-panel id="sampleScanOpen" testid="sampleScanOpen" :open="true">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, after a code was accepted</h3>
                <x-scan-panel id="sampleScanAccepted" testid="sampleScanAccepted" :open="true" answer="Sample Person is checked in." :tone="\App\Enums\ScanTone::Accepted">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, after a warning</h3>
                <x-scan-panel id="sampleScanWarning" testid="sampleScanWarning" :open="true" answer="Another Person was already checked in at 6:42 PM." :tone="\App\Enums\ScanTone::Warning">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, after a refusal</h3>
                <x-scan-panel id="sampleScanRefused" testid="sampleScanRefused" :open="true" answer="This code is too old. Ask for a new one." :tone="\App\Enums\ScanTone::Refused">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Sending a form, with no camera</h3>
                <form id="sampleScanSend" method="post" action="{{ $send }}">@csrf</form>
                <x-scan-panel id="sampleScanForm" testid="sampleScanForm" form="sampleScanSend" />
            </div>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="codePartsTitle" data-testid="codeParts">
        <h2 class="mh-kit-part__title" id="codePartsTitle">The code panel</h2>
        <p class="mh-kit-part__line">The code's drawing comes with the page that uses it. Each button sends its form to an address that keeps nothing.</p>
        <form id="sampleCodeNewCode" method="post" action="{{ $send }}">@csrf</form>
        <form id="sampleCodeClose" method="post" action="{{ $send }}">@method('DELETE')@csrf</form>
        <form id="sampleCodeLetIn" method="post" action="{{ $send }}">@csrf</form>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, the code shown</h3>
                <x-code-panel testid="sampleCodeOpen" :state="\App\Enums\CodePanelState::Open" new-code-form="sampleCodeNewCode" close-form="sampleCodeClose">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The code</span>
                </x-code-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">A person paying</h3>
                <x-code-panel testid="sampleCodePaying" :state="\App\Enums\CodePanelState::Paying" let-in-form="sampleCodeLetIn" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Used, the person on the roster</h3>
                <x-code-panel testid="sampleCodeUsed" :state="\App\Enums\CodePanelState::Used" name="Sample Person" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Ended, nobody used it</h3>
                <x-code-panel testid="sampleCodeEnded" :state="\App\Enums\CodePanelState::Ended" />
            </div>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="liveScanTitle" data-testid="liveScan">
        <h2 class="mh-kit-part__title" id="liveScanTitle">The scan panel, live</h2>
        <p class="mh-kit-part__line">Any code read is answered as a code accepted. Nothing here is kept.</p>
        @include('portal.teaching.scanPanel', ['scan' => $scan])
    </section>

    <section class="mh-kit-part" aria-labelledby="rosterPartsTitle" data-testid="rosterParts">
        <h2 class="mh-kit-part__title" id="rosterPartsTitle">The roster</h2>
        <p class="mh-kit-part__line">Each button is a form of its own and works with script off. Nothing here is kept.</p>
        <x-roster label="Registered for the sample class" testid="sampleRoster">
            <x-roster.row name="Sample Person" :check-in="$send" :completion="$send" key="sampleKeyOne" testid="sampleRowWaiting" />
            <x-roster.row name="Another Person" :guests="2" :check-in="$send" :completion="$send" key="sampleKeyTwo" testid="sampleRowGuests" />
            <x-roster.row name="A Third Person" :waiver-signed="false" :check-in="$send" :completion="$send" key="sampleKeyThree" testid="sampleRowWaiver" />
            <x-roster.row name="A Fourth Person" :guests="1" :checked-in-at="$arrived" :check-in="$send" :completion="$send" testid="sampleRowCheckedIn" />
            <x-roster.row name="A Fifth Person" :checked-in-at="$arrived" :completed="true" :check-in="$send" :completion="$send" testid="sampleRowCompleted" />
            <x-roster.row name="A Sixth Person" :photo="$photo" :photo-width="$photoSize" :photo-height="$photoSize" :guests="1" :check-in="$send" :completion="$send" key="sampleKeySix" testid="sampleRowPhoto" />
            <x-roster.row name="A Seventh Person" :photo="$photo" :photo-width="$photoSize" :photo-height="$photoSize" :checked-in-at="$arrived" :completed="true" :editable="false" :check-in="$send" :completion="$send" testid="sampleRowLockedDone" />
            <x-roster.row name="An Eighth Person" :editable="false" :check-in="$send" :completion="$send" testid="sampleRowLockedAbsent" />
            <x-roster.row name="A Ninth Person" :check-in="$send" :completion="$send" :no-show-action="$send" :check-in-change="$send" key="sampleKeyNine" testid="sampleRowOffersNoShow" />
            <x-roster.row name="A Tenth Person" :no-show="true" :check-in="$send" :completion="$send" :no-show-action="$send" :check-in-change="$send" key="sampleKeyTen" testid="sampleRowNoShow" />
            <x-roster.row name="An Eleventh Person" :checked-in-at="$arrived" :late="true" :check-in="$send" :completion="$send" :no-show-action="$send" :check-in-change="$send" testid="sampleRowLate" />
            <x-roster.row name="A Twelfth Person" :checked-in-at="$arrived" :late="true" :left-early="true" :check-in="$send" :completion="$send" :no-show-action="$send" :check-in-change="$send" testid="sampleRowLateLeftEarly" />
            <x-roster.row name="A Thirteenth Person" :checked-in-at="$arrived" :late="true" :left-early="true" :editable="false" :check-in="$send" :completion="$send" testid="sampleRowLockedMarks" />
            <x-roster.row name="A Fourteenth Person" :no-show="true" :editable="false" :check-in="$send" :completion="$send" testid="sampleRowLockedNoShow" />
            <x-roster.row name="A Fifteenth Person" :waiver-signed="false" :arrived="true" :check-in="$send" :completion="$send" :no-show-action="$send" :check-in-change="$send" testid="sampleRowArrived" />
            <x-roster.row name="A Sixteenth Person" :identity-checked="false" :identity-check="$send" :check-in="$send" :completion="$send" key="sampleKeySixteen" testid="sampleRowIdNotChecked" />
            <x-roster.row name="A Seventeenth Person" :identity-checked="true" :orientation-photo="$send" :checked-in-at="$arrived" :check-in="$send" :completion="$send" testid="sampleRowIdChecked" />
            <x-roster.row name="An Eighteenth Person" :guests="2" :guests-present="0" :guests-change="$send" :checked-in-at="$arrived" :check-in="$send" :completion="$send" :check-in-change="$send" testid="sampleRowGuestsNone" />
            <x-roster.row name="A Nineteenth Person" :guests="2" :guests-present="1" :guests-change="$send" :checked-in-at="$arrived" :check-in="$send" :completion="$send" :check-in-change="$send" testid="sampleRowGuestsSome" />
            <x-roster.row name="A Twentieth Person" :guests="2" :guests-present="2" :guests-change="$send" :checked-in-at="$arrived" :check-in="$send" :completion="$send" :check-in-change="$send" testid="sampleRowGuestsAll" />
        </x-roster>
    </section>
</x-layouts.portal>
