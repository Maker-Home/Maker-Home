{{--
    Links, on the member's side (App\Http\Controllers\Portal\Teaching\ShowClassLinks, EVT-11, POR-12), a
    page of its own made for a phone (<x-modal-page>): for a class of a run ($ofRun), first the three
    choices, This event, This and following events and All events ($chosen), with a refusal of the choice
    under them ($rangeFault); then the course's documents, read only, under "Course documents" with the line
    that only an admin can change them (portal.documents.carried), where the course carries any; then the
    class's links (<x-repeater>, portal.teaching.linkRow), each with Edit and Remove, Move up and Move down
    where there are two or more (public/assets/orderRows.js), and "+ Add link" under them, drawn disabled
    with its words at twenty; and Save, which sends the list whole (SetClassLinks). A refusal is drawn in the
    server's words at the field it names, under the rows where it names the list, and above the form
    otherwise ($refusal), with what was typed kept. Where the person may not set the class's links now
    ($allowed false) the page says only that, with the way back, and draws no field.
--}}
@use('App\ApiClient\EventRange')
@use('App\Http\Controllers\Portal\Teaching\SetClassLinks')
@use('App\Http\Controllers\Portal\Teaching\ShowClassLinks')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Kit\NoPermission')
<x-layouts.portal :title="ShowClassLinks::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    @if (! $allowed)
        <h1 class="h2">{{ ShowClassLinks::TITLE }}</h1>
        <p class="mb-1 fw-medium">{{ $event->title }}</p>
        <div class="alert alert-info" role="status" data-testid="classLinksNotAllowed">{{ NoPermission::WORDS }}</div>
        <a class="btn btn-outline-secondary" href="{{ $back }}">Back</a>
    @else
        <x-modal-page :title="ShowClassLinks::TITLE" id="classLinks" testid="classLinksForm" save="Save" method="put"
                      :back="$back" :action="$action" :refusal="$refusal"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), SetClassLinks::FORM, $event->etag)">
            <x-slot:line>{{ $event->title }}. Only the people registered see them, after the course's documents.</x-slot:line>
            @if ($ofRun)
                <fieldset class="mb-3" data-testid="classLinksRange">
                    <legend class="form-label">Which classes</legend>
                    @foreach (EventRange::cases() as $range)
                        <div class="form-check" data-testid="classLinksRange-{{ $range->value }}">
                            <input class="form-check-input" type="radio" id="classLinks-range-{{ $loop->index }}" name="{{ SetClassLinks::RANGE }}" value="{{ $range->value }}" @checked($range === $chosen)
                                   @if ($rangeFault !== null) aria-describedby="classLinks-range-error" @endif>
                            <label class="form-check-label" for="classLinks-range-{{ $loop->index }}">{{ EventWords::range($range) }}</label>
                        </div>
                    @endforeach
                    @if ($rangeFault !== null)
                        <div class="invalid-feedback d-block" id="classLinks-range-error" data-testid="classLinksRangeFault">{{ $rangeFault }}</div>
                    @endif
                </fieldset>
            @endif
            @if (($event->documents ?? []) !== [])
                <div class="mb-3" data-testid="classLinksCourseDocuments">
                    <p class="form-label mb-1">Course documents</p>
                    <p class="form-hint mt-0 mb-1">{{ ShowClassLinks::COURSE_DOCUMENTS }}</p>
                    @include('portal.documents.carried', ['documents' => $event->documents, 'links' => [], 'layout' => 'lines', 'testid' => 'courseDocuments'])
                </div>
            @endif
            <fieldset class="mb-3" data-testid="classLinksRows">
                <legend class="form-label">Class links</legend>
                <p class="form-hint mt-0">Slides, a video or a page to read, in this order.</p>
                <x-repeater :name="SetClassLinks::FIELD" thing="link" :rows="$rows" :blank="['title' => '', 'address' => '', 'position' => '']" row="portal.teaching.linkRow"
                            :with="['form' => $form, 'faults' => $faults]" testid="classLinkRow" :most="ShowClassLinks::MOST" :most-words="ShowClassLinks::MOST_WORDS" ordered />
                @if ($faults->fieldFor($form, SetClassLinks::FIELD) !== null)
                    <div class="invalid-feedback d-block" data-testid="classLinksFault">{{ $faults->fieldFor($form, SetClassLinks::FIELD) }}</div>
                @endif
            </fieldset>
        </x-modal-page>
    @endif
</x-layouts.portal>
