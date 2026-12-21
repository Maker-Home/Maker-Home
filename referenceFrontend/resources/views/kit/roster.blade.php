{{--
    The roster's parts (App\Http\Controllers\Kit\ShowRosterParts), in the member's layout, with sample
    words: the scan panel (<x-feature::sessions.scan-panel>) closed, open with a stand-in for the camera's view, open
    under an answer in each of its three tones, and with its button sending a form of the page to $send; the code panel (<x-code-panel>) in each of its four
    states, open with a stand-in for the code, its buttons sending the page's own forms to $send, and with
    the words of the code to sign, open, signed and ended; then the
    roster (<x-feature::sessions.roster>) in its groups with a row in each state: not here yet, with guests, with something
    not signed yet, with a photo and with a badge of messages, one unread, a no-show, waiting to sign with Show code before and after a
    link is sent, and with it drawn disabled, here with guests all or some, late, with
    Mark completed and Completed, and with marks that can no longer be changed; and a person's sheet
    (<x-feature::sessions.roster.sheet>), which each row's More ($more) opens in the modal, taken from this page, and the
    sheet of a person waiting, with Email the link.
    The panel's button opens nothing and nothing reads a code. Each row's and the sheet's forms send to
    $send, which keeps nothing and comes back here: the scan panel's and the code panel's forms in place,
    each redrawing its own section (#scanParts, #codeParts), and the row's as ordinary forms, since they
    name the teaching card's parts, which this page does not draw.
    $arrived is the sample moment of a check-in, $photo a sample photo's address and $photoSize its width
    and height, $photoHref a stand-in for the address of the photo drawn large, so the rows show the link, $code a stand-in for the page of a person's code to sign, the code panels' section, so Show code shows its link, $components the overview of Frontend components.

    Under the samples, the teaching card's live scan panel (portal.teaching.scanPanel) with its script,
    public/assets/portal/scan.js: $scan's form sends a code to the kit's own address, which answers as the
    card does to a code accepted, and the panel's part (#liveScanPart, App\Http\Controllers\Kit\ShowRosterParts::SCAN)
    is redrawn in place with that answer, the camera kept open.
--}}
<x-layouts.portal title="Roster parts" width="reading">
    <x-slot:scripts>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Roster parts" :back="$components" back-label="Frontend components">
        The scan panel, the code panel and the roster's row, in each of their states.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="scanPartsTitle" id="scanParts" data-mh-part data-testid="scanParts">
        <h2 class="mh-kit-part__title" id="scanPartsTitle">The scan panel</h2>
        <p class="mh-kit-part__line">The camera's view and what reads a code come with the page that uses it.</p>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Closed, before the first scan</h3>
                <x-feature::sessions.scan-panel id="sampleScanClosed" testid="sampleScanClosed" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, before the first scan</h3>
                <x-feature::sessions.scan-panel id="sampleScanOpen" testid="sampleScanOpen" :open="true">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-feature::sessions.scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, after a code was accepted</h3>
                <x-feature::sessions.scan-panel id="sampleScanAccepted" testid="sampleScanAccepted" :open="true" answer="Sample Person is checked in." :tone="\App\Enums\ScanTone::Accepted">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-feature::sessions.scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, after a warning</h3>
                <x-feature::sessions.scan-panel id="sampleScanWarning" testid="sampleScanWarning" :open="true" answer="Another Person was already checked in at 6:42 PM." :tone="\App\Enums\ScanTone::Warning">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-feature::sessions.scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Open, after a refusal</h3>
                <x-feature::sessions.scan-panel id="sampleScanRefused" testid="sampleScanRefused" :open="true" answer="This code is too old. Ask for a new one." :tone="\App\Enums\ScanTone::Refused">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The camera's view</span>
                </x-feature::sessions.scan-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Sending a form, with no camera</h3>
                <form id="sampleScanSend" method="post" action="{{ $send }}" data-mh-target="scanParts">@csrf</form>
                <x-feature::sessions.scan-panel id="sampleScanForm" testid="sampleScanForm" form="sampleScanSend" />
            </div>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="codePartsTitle" id="codeParts" data-mh-part data-testid="codeParts">
        <h2 class="mh-kit-part__title" id="codePartsTitle">The code panel</h2>
        <p class="mh-kit-part__line">The code's drawing comes with the page that uses it. Each button sends its form to an address that keeps nothing.</p>
        <form id="sampleCodeNewCode" method="post" action="{{ $send }}" data-mh-target="codeParts">@csrf</form>
        <form id="sampleCodeClose" method="post" action="{{ $send }}" data-mh-target="codeParts">@method('DELETE')@csrf</form>
        <form id="sampleCodeLetIn" method="post" action="{{ $send }}" data-mh-target="codeParts">@csrf</form>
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
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">The code to sign, shown</h3>
                <x-code-panel testid="sampleSigningOpen" :state="\App\Enums\CodePanelState::Open" new-code-form="sampleCodeNewCode" close-form="sampleCodeClose"
                              :steps="\App\Services\Portal\TeachingSignatureRequests::steps('A Third Person', 10, 'Shop safety agreement')">
                    <span class="mh-scan__stand-in"><x-icon name="qrcode" /> The code</span>
                </x-code-panel>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">The code to sign, signed</h3>
                <x-code-panel testid="sampleSigningUsed" :state="\App\Enums\CodePanelState::Used" :used="\App\Services\Portal\TeachingSignatureRequests::usedWords('A Third Person')" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">The code to sign, ended unsigned</h3>
                <x-code-panel testid="sampleSigningEnded" :state="\App\Enums\CodePanelState::Ended" :ended="\App\Services\Portal\TeachingSignatureRequests::endedWords('A Third Person')" />
            </div>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="liveScanTitle" data-testid="liveScan">
        <h2 class="mh-kit-part__title" id="liveScanTitle">The scan panel, live</h2>
        <p class="mh-kit-part__line">Any code read is answered as a code accepted. Nothing here is kept.</p>
        <div id="liveScanPart" data-mh-part>
            @include('portal.teaching.scanPanel', ['scan' => $scan, 'kit' => true])
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="rosterPartsTitle" data-testid="rosterParts">
        <h2 class="mh-kit-part__title" id="rosterPartsTitle">The roster</h2>
        <p class="mh-kit-part__line">Each button is a form of its own and works with script off. Nothing here is kept.</p>
        <x-feature::sessions.roster heading="Waiting for a signature" :count="3" testid="sampleWaitingGroup">
            <x-feature::sessions.roster.row name="A Third Person" :signed="false" :arrived="true" :more="$more" testid="sampleRowArrived"
                          :signing="['href' => $code, 'permitted' => true]" />
            <x-feature::sessions.roster.row name="A Thirteenth Person" :signed="false" :arrived="true" :more="$more" testid="sampleRowLinkSent"
                          :signing="['href' => $code, 'permitted' => true]" sent="Link sent to s•••@e•••.com at 9:58" />
            <x-feature::sessions.roster.row name="A Fourteenth Person" :signed="false" :arrived="true" :editable="false" testid="sampleRowSigningNoPermission"
                          :signing="['href' => $code, 'permitted' => false]" />
        </x-feature::sessions.roster>
        <x-feature::sessions.roster heading="Not here yet" :count="5" testid="sampleRoster">
            <x-feature::sessions.roster.row name="Sample Person" :check-in="$send" :more="$more" key="sampleKeyOne" testid="sampleRowWaiting" />
            <x-feature::sessions.roster.row name="Another Person" :guests="2" :check-in="$send" :more="$more" key="sampleKeyTwo" testid="sampleRowGuests"
                          :messages="2" :unread="1" :messages-href="route('kit.roster', [], false).'#sampleWaitingSheet'" />
            <x-feature::sessions.roster.row name="A Fourth Person" :signed="false" :check-in="$send" :more="$more" key="sampleKeyThree" testid="sampleRowUnsigned" />
            <x-feature::sessions.roster.row name="A Fifth Person" :photo="$photo" :photo-href="$photoHref" :photo-width="$photoSize" :photo-height="$photoSize" :check-in="$send" :more="$more" key="sampleKeySix" testid="sampleRowPhoto" />
            <x-feature::sessions.roster.row name="A Sixth Person" :no-show="true" :check-in="$send" :more="$more" key="sampleKeyTen" testid="sampleRowNoShow" />
        </x-feature::sessions.roster>
        <x-feature::sessions.roster heading="Here" :count="5" testid="sampleHereGroup">
            <x-feature::sessions.roster.row name="A Seventh Person" :guests="3" :guests-present="3" :checked-in-at="$arrived" :more="$more" testid="sampleRowCheckedIn" />
            <x-feature::sessions.roster.row name="An Eighth Person" :guests="2" :guests-present="1" :checked-in-at="$arrived" :late="true" :more="$more" testid="sampleRowGuestsSome" />
            <x-feature::sessions.roster.row name="A Ninth Person" :checked-in-at="$arrived" :completion="$send" :more="$more" testid="sampleRowMarkCompleted" />
            <x-feature::sessions.roster.row name="A Tenth Person" :checked-in-at="$arrived" :left-early="true" :completed="true" :completion="$send" :more="$more" testid="sampleRowCompleted" />
            <x-feature::sessions.roster.row name="An Eleventh Person" :photo="$photo" :photo-href="$photoHref" :photo-width="$photoSize" :photo-height="$photoSize" :checked-in-at="$arrived" :completed="true" :editable="false" testid="sampleRowLockedDone" />
        </x-feature::sessions.roster>
        <x-feature::sessions.roster heading="Did not come" :count="1" testid="sampleLockedGroup">
            <x-feature::sessions.roster.row name="A Twelfth Person" :no-show="true" :editable="false" testid="sampleRowLockedNoShow" />
        </x-feature::sessions.roster>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample" id="sampleSheet">
                <h3 class="mh-kit-sample__title">A person's sheet, which More opens</h3>
                <x-feature::sessions.roster.sheet name="An Eighth Person" line="Checked in 9:52. Late." :back="$components" testid="sampleSheet" :level="4"
                                :guests="['present' => 1, 'of' => 2, 'action' => $send]"
                                :acts="[
                                    ['words' => 'Late', 'action' => $send, 'method' => 'PATCH', 'fields' => ['late' => '0'], 'testid' => 'Late', 'pressed' => true],
                                    ['words' => 'Left early', 'action' => $send, 'method' => 'PATCH', 'fields' => ['leftEarly' => '1'], 'testid' => 'LeftEarly', 'pressed' => false],
                                    ['words' => 'Undo check-in', 'action' => $send, 'method' => 'DELETE', 'fields' => [], 'testid' => 'UndoCheckIn'],
                                ]" />
            </div>
            <div class="mh-kit-sample" id="sampleWaitingSheet">
                <h3 class="mh-kit-sample__title">The sheet of a person waiting to sign</h3>
                <x-feature::sessions.roster.sheet name="A Third Person" line="Waiting for a signature: Shop safety agreement." :back="$components" testid="sampleWaitingSheet" :level="4"
                                :email="['action' => $send, 'key' => 'sampleKeyEmail', 'hint' => 's•••@e•••.com', 'guardian' => true, 'permitted' => true, 'fault' => null, 'typed' => '']"
                                :acts="[['words' => 'Undo arrival', 'action' => $send, 'method' => 'DELETE', 'fields' => [], 'testid' => 'Undo']]" />
            </div>
        </div>
    </section>
</x-layouts.portal>
