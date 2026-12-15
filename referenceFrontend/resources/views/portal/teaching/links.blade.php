{{--
    Links, on the member's side (App\Http\Controllers\Portal\Teaching\ShowSessionLinks, EVT-11, POR-12), a
    page of its own made for a phone (<x-modal-page>): for a class of a run ($ofRun), first the three
    choices, This session, This and following sessions and All sessions ($chosen), with a refusal of the choice
    under them ($rangeFault); then the program's documents, read only, under "Program documents" with the line
    that only an admin can change them (portal.documents.carried), where the program carries any; then the
    program's links, read only, under "Program links" with the line that only an admin can change them, where
    the server gives any; then the class's links (<x-repeater>, events.linkRow), each with Edit and Remove, Move up and Move down
    where there are two or more (public/assets/orderRows.js), and "+ Add link" under them, drawn disabled
    with its words at twenty; and Save, which sends the list whole (SetSessionLinks). A refusal is drawn in the
    server's words at the field it names, under the rows where it names the list, and above the form
    otherwise ($refusal), with what was typed kept. Where the person may not set the class's links now
    ($allowed false) the page says only that, with the way back, and draws no field.
--}}
@use('App\ApiClient\SessionRange')
@use('App\Http\Controllers\Portal\Teaching\SetSessionLinks')
@use('App\Http\Controllers\Portal\Teaching\ShowSessionLinks')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Kit\NoPermission')
<x-layouts.portal :title="ShowSessionLinks::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    @if (! $allowed)
        <x-page-header :title="ShowSessionLinks::TITLE" :back="$back">{{ $session->title }}</x-page-header>
        <x-alert tone="info" data-testid="classLinksNotAllowed">{{ NoPermission::WORDS }}</x-alert>
    @else
        <x-modal-page :title="ShowSessionLinks::TITLE" id="classLinks" testid="classLinksForm" save="Save" method="put"
                      :back="$back" :action="$action" :refusal="$refusal"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), SetSessionLinks::FORM, $session->etag)">
            <x-slot:line>{{ $session->title }}. Only the people registered see them, after the program's documents.</x-slot:line>
            @if ($ofRun)
                <x-choices class="mb-3" data-testid="classLinksRange" :name="SetSessionLinks::RANGE" id="classLinks-range" label="Which classes" stacked :hide-label="false" :value="$chosen?->value" :error="$rangeFault" testid="classLinksRange"
                           :choices="collect(SessionRange::cases())->mapWithKeys(static fn (SessionRange $range): array => [$range->value => SessionWords::range($range)])->all()" />
            @endif
            @if (($session->documents ?? []) !== [])
                <div class="mb-3" data-testid="classLinksProgramDocuments">
                    <p class="form-label mb-1">Program documents</p>
                    <p class="form-hint mt-0 mb-1">{{ ShowSessionLinks::PROGRAM_DOCUMENTS }}</p>
                    @include('portal.documents.carried', ['documents' => $session->documents, 'links' => [], 'layout' => 'lines', 'testid' => 'programDocuments'])
                </div>
            @endif
            @if (($session->programLinks ?? []) !== [])
                <div class="mb-3" data-testid="classLinksProgramLinks">
                    <p class="form-label mb-1">Program links</p>
                    <p class="form-hint mt-0 mb-1">{{ ShowSessionLinks::PROGRAM_LINKS }}</p>
                    @include('portal.documents.carried', ['programLinks' => $session->programLinks, 'links' => [], 'layout' => 'lines', 'testid' => 'programLinks'])
                </div>
            @endif
            <fieldset class="mb-3" data-testid="classLinksRows">
                <legend class="form-label">Class links</legend>
                <p class="form-hint mt-0">Slides, a video or a page to read, in this order.</p>
                <x-repeater :name="SetSessionLinks::FIELD" thing="link" :rows="$rows" :blank="['title' => '', 'url' => '', 'position' => '']" row="sessions.linkRow"
                            :with="['form' => $form, 'faults' => $faults]" testid="classLinkRow" :most="ShowSessionLinks::MOST" :most-words="ShowSessionLinks::MOST_WORDS" ordered />
                @if ($faults->fieldFor($form, SetSessionLinks::FIELD) !== null)
                    <div class="invalid-feedback d-block" data-testid="classLinksFault">{{ $faults->fieldFor($form, SetSessionLinks::FIELD) }}</div>
                @endif
            </fieldset>
        </x-modal-page>
    @endif
</x-layouts.portal>
