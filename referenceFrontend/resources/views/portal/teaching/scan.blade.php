{{--
    Scan on the teaching card (App\Http\Controllers\Portal\Teaching\ShowScan, POR-12, EVT-9), which the card's
    Scan opens in the kit's modal; a page of its own with script off. The title, "Scan", and under it the class
    ($line). Then the scan panel (portal.teaching.scanPanel, $scan) with the camera's view, the answer to the
    last scan in its tone and its offers, and the panel's two hidden forms, the code read (#scanForm) and the
    confirmation of a class too early (#scanEarly): Add a walk-in under "not registered", a link the modal opens in the
    same dialog (portal.teaching.walkIn), and Check in under a scan too early. public/assets/portal/scan.js,
    which the card loads, opens the camera as the modal opens, keeps it across each scan's answer, which is
    this page drawn again in the same dialog (data-mh-modal-stays), and stops it when the modal closes; where
    the camera cannot be opened the answer line says so, and nothing else is offered. With script off the
    panel stays hidden, and the page draws instead a form that takes the code typed (#scanTyped), its Check in
    sending it as the camera does, under the answer to the last scan. A refusal of the scan stands over the
    panel in the server's words ($refused). Where the person may not take the attendance ($permitted false)
    the page says so with the kit's sentence and draws no panel. Close, back to the card ($back), the box's
    own; the card's parts its opener names are redrawn when it closes (data-mh-modal-changes).
--}}
@use('App\Services\Sessions\RosterActions')
@use('App\Support\Kit\NoPermission')
<x-layouts.portal :title="$title" width="reading">
    <x-slot:scripts>
        @if ($permitted)
            <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    <x-modal-page :title="$title" :back="$back" read-only changes id="scanPage" testid="scanPage" :refusal="$refused">
        <x-slot:line>{{ $line }}</x-slot:line>
        @if (! $permitted)
            <p class="mb-0" data-testid="scanNotPermitted">{{ NoPermission::WORDS }}</p>
        @else
            @include('portal.teaching.scanPanel', ['scan' => $scan, 'noCamera' => $noCamera])
            <form method="post" action="{{ $scan['action'] }}" id="scanForm" hidden>
                @csrf
                <input type="hidden" name="{{ RosterActions::CREDENTIAL }}" value="">
            </form>
            <form method="post" action="{{ $scan['action'] }}" id="{{ RosterActions::EARLY_FORM }}" hidden>
                @csrf
                <input type="hidden" name="{{ \App\Services\Sessions\EarlyCheckIns::FIELD }}" value="1">
            </form>
            <noscript>
                <form method="post" action="{{ $scan['action'] }}" id="scanTyped" data-testid="scanTyped">
                    @csrf
                    <x-field form="scanTyped" :field="RosterActions::CREDENTIAL" label="Code" testid="scanTypedCode" />
                    <x-feature::sessions.scan-panel id="scanTypedPanel" form="scanTyped" label="Check in" :answer="$scan['answer']" :tone="$scan['tone']" testid="scanTypedPanel">
                        @if ($scan['offer'] !== null)
                            <x-slot:offer><x-button variant="soft" :href="$scan['offer']" testid="scanTypedWalkIn">Add a walk-in</x-button></x-slot:offer>
                        @elseif ($scan['early'])
                            <x-slot:offer><x-button variant="primary" testid="scanTypedEarly" form="{{ RosterActions::EARLY_FORM }}">Check in</x-button></x-slot:offer>
                        @endif
                    </x-feature::sessions.scan-panel>
                </form>
            </noscript>
        @endif
    </x-modal-page>
</x-layouts.portal>
