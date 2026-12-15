{{--
    Note, on the member's side (App\Http\Controllers\Portal\Teaching\ShowSessionNote, EVT-11), a page of its own
    made for a phone (<x-modal-page>): the session's note, shown beneath its program's description for this
    session alone, as one text area, and Save, which sends it alone (SetSessionNote). A refusal is drawn in the
    server's words at the field, with what was typed kept. Where the person may not change the note now
    ($allowed false) the page says only that, with the way back, and draws no field.
--}}
@use('App\Http\Controllers\Portal\Teaching\SetSessionNote')
@use('App\Http\Controllers\Portal\Teaching\ShowSessionNote')
@use('App\Support\Kit\NoPermission')
<x-layouts.portal :title="ShowSessionNote::TITLE" width="reading">
    @if (! $allowed)
        <x-page-header :title="ShowSessionNote::TITLE" :back="$back">{{ $session->title }}</x-page-header>
        <x-alert tone="info" data-testid="sessionNoteNotAllowed">{{ NoPermission::WORDS }}</x-alert>
    @else
        <x-modal-page :title="ShowSessionNote::TITLE" id="sessionNote" testid="sessionNoteForm" save="Save" method="patch"
                      :back="$back" :action="$action" :refusal="$refusal"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), SetSessionNote::FORM, $session->etag)">
            <x-slot:line>{{ $session->title }}. The description and the picture are the program's; the note is this session's alone.</x-slot:line>
            <x-field :form="$form" :faults="$faults" :field="SetSessionNote::FIELD" label="Note" type="textarea" :value="$session->note ?? ''"
                     hint="Shown beneath the program's description, for this session alone, such as what to bring this time. Left empty, there is none." testid="sessionNote" />
        </x-modal-page>
    @endif
</x-layouts.portal>
