{{--
    The scan panel of a roster (docs/design.md POR-12, EVT-9), for the teaching card's scan page
    (portal.teaching.scan), which the card's Scan opens in the kit's modal, and the kit's live sample:
    <x-feature::sessions.scan-panel> with the camera's picture in its view, the one form a code read is sent
    by, and the line public/assets/portal/scan.js shows in the panel's answer line where the camera cannot be
    opened ($noCamera, the kit's "Check in by name below." where the page gives none).
    It is drawn hidden: the script shows it where the browser can open a camera, so with script off there is
    no button that does nothing. The form carries the forgery field and the code alone, empty until the script
    puts a code in and sends it; the frontend makes the idempotency key. The script finds the panel and the
    form by their ids, and loads the decoder from the address the panel names where the browser has no reader
    of its own.

    $scan is the panel: `action`, where the form sends a code, and `answer` and `tone`, the answer to the
    last scan where there was one, and `offer`, where there is one, the address of the walk-in's page, drawn
    under an answer that the person is not registered as Add a walk-in, a link the modal opens in the same
    dialog (docs/design.md EVT-40); and `early`, whether the scan came too early (docs/design.md EVT-9), drawn
    as Check in, which sends the panel's second form, the confirmation of the class with no code, which comes
    back with the panel asking for the code again.

    The scan page draws both forms itself, inside its modal's body, where their answer is the scan page again,
    which the modal draws in the same dialog, and the script keeps the camera across it. On the kit's page
    ($kit) this draws them, each naming the part that holds the panel there
    (App\Http\Controllers\Kit\ShowRosterParts::SCAN), so a scan is answered in place (public/assets/parts.js).
--}}
@use('App\Enums\ScanTone')
@use('App\Services\Sessions\RosterActions')
@php
    $kit ??= false;
    $noCamera ??= 'The camera could not be opened. Check in by name below.';
@endphp
<div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
    <x-feature::sessions.scan-panel id="scan" testid="scanPanel" :answer="$scan['answer']" :tone="$scan['tone']">
        <video playsinline muted data-mh-scan-video></video>
        @if (($scan['offer'] ?? null) !== null)
            <x-slot:offer><x-button variant="soft" testid="scanWalkIn" :href="$scan['offer']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER">Add a walk-in</x-button></x-slot:offer>
        @elseif ($scan['early'] ?? false)
            <x-slot:offer><x-button variant="primary" testid="scanEarly" form="{{ RosterActions::EARLY_FORM }}">Check in</x-button></x-slot:offer>
        @endif
    </x-feature::sessions.scan-panel>
    @if ($kit)
        <form method="post" action="{{ $scan['action'] }}" id="scanForm" hidden data-mh-target="{{ \App\Http\Controllers\Kit\ShowRosterParts::SCAN }}">
            @csrf
            <input type="hidden" name="{{ RosterActions::CREDENTIAL }}" value="">
        </form>
        <form method="post" action="{{ $scan['action'] }}" id="{{ RosterActions::EARLY_FORM }}" hidden data-mh-target="{{ \App\Http\Controllers\Kit\ShowRosterParts::SCAN }}">
            @csrf
            <input type="hidden" name="{{ \App\Services\Sessions\EarlyCheckIns::FIELD }}" value="1">
        </form>
    @endif
    <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> {{ $noCamera }}</template>
</div>
