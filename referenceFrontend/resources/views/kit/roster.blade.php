{{--
    The roster's parts (App\Http\Controllers\Kit\ShowRosterParts), in the member's layout, with sample
    words: the scan panel (<x-scan-panel>) closed, open with a stand-in for the camera's view, and open
    under an answer in each of its three tones; then the roster (<x-roster>) with a row in each state.
    The panel's button opens nothing and nothing reads a code. Each row's forms send to $send, which keeps
    nothing and comes back here. $arrived is the sample moment of a check-in, $components the component
    page in the member's layout.
--}}
<x-layouts.portal title="Roster parts" width="reading">
    <x-page-header title="Roster parts" :back="$components" back-label="Components">
        The scan panel and the roster's row, in each of their states.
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
        </div>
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
        </x-roster>
    </section>
</x-layouts.portal>
