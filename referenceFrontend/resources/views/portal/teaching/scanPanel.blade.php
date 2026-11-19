{{--
    The scan panel of a roster (docs/design.md POR-12, EVT-9), for the teaching card and the kit's live
    sample: <x-scan-panel> with the camera's picture in its view, the one form a code read is sent by,
    and the line public/assets/portal/scan.js shows in the panel's answer line where the camera cannot be
    opened.
    It is drawn hidden: the script shows it where the browser can open a camera, so with script off or
    with no camera there is no button that does nothing. The form carries the forgery field and the code
    alone, empty until the script puts a code in and sends it; the frontend makes the idempotency key.
    The script finds the panel and the form by their ids, and loads the decoder from the address the
    panel names where the browser has no reader of its own.

    $scan is the panel: `action`, where the form sends a code, and `answer` and `tone`, the answer to the
    last scan where there was one, and `offer`, where there is one, the id of the form that Add a walk-in
    sends, drawn under an answer that the person is not registered (docs/design.md EVT-40); and `early`,
    whether the scan came too early (docs/design.md EVT-9), drawn as Check in, which sends the panel's
    second form, the confirmation of the meeting with no code, which comes back with the panel asking for
    the code again.

    Both forms name the parts of the page their answer redraws (data-mh-target): on the teaching card
    App\Http\Controllers\Portal\Teaching\ShowTeachingCard::SCAN, the panel with the roster, its summary,
    its codes and Submit's count; on the kit's page ($kit) the part that holds the panel there. So a scan
    is answered in place (public/assets/parts.js), and the script keeps the camera across it.

    For the practice class ($practice, POR-21) the panel is drawn shown, with no camera view, no decoder
    and no templates, and its button sends the scan form itself, which reads no code.
--}}
@use('App\Enums\ScanTone')
@use('App\Services\Events\RosterActions')
@php
    $practice ??= false;
    $kit ??= false;
@endphp
@if ($practice)
<div id="scanPanel" class="mb-3" data-mh-tour-target="scanPanel">
@else
<div id="scanPanel" class="mb-3" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
@endif
    <x-scan-panel id="scan" testid="scanPanel" :answer="$scan['answer']" :tone="$scan['tone']" :form="$practice ? 'scanForm' : null">
        @unless ($practice)
            <video playsinline muted data-mh-scan-video></video>
        @endunless
        @if (($scan['offer'] ?? null) !== null)
            <x-slot:offer><button type="submit" form="{{ $scan['offer'] }}" class="btn mh-btn--soft" data-testid="scanWalkIn" data-mh-tour-target="addWalkIn">Add a walk-in</button></x-slot:offer>
        @elseif ($scan['early'] ?? false)
            <x-slot:offer><button type="submit" form="{{ RosterActions::EARLY_FORM }}" class="btn btn-primary" data-testid="scanEarly">Check in</button></x-slot:offer>
        @endif
    </x-scan-panel>
    @if ($kit)
        <form method="post" action="{{ $scan['action'] }}" id="scanForm" hidden data-mh-target="{{ \App\Http\Controllers\Kit\ShowRosterParts::SCAN }}">
            @csrf
            <input type="hidden" name="{{ RosterActions::CREDENTIAL }}" value="">
        </form>
        <form method="post" action="{{ $scan['action'] }}" id="{{ RosterActions::EARLY_FORM }}" hidden data-mh-target="{{ \App\Http\Controllers\Kit\ShowRosterParts::SCAN }}">
            @csrf
            <input type="hidden" name="{{ \App\Services\Events\EarlyCheckIns::FIELD }}" value="1">
        </form>
    @else
        <form method="post" action="{{ $scan['action'] }}" id="scanForm" hidden data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::SCAN }}">
            @csrf
            <input type="hidden" name="{{ RosterActions::CREDENTIAL }}" value="">
        </form>
        <form method="post" action="{{ $scan['action'] }}" id="{{ RosterActions::EARLY_FORM }}" hidden data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::SCAN }}">
            @csrf
            <input type="hidden" name="{{ \App\Services\Events\EarlyCheckIns::FIELD }}" value="1">
        </form>
    @endif
    @unless ($practice)
        <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> The camera could not be opened. Check in by name below.</template>
    @endunless
</div>
