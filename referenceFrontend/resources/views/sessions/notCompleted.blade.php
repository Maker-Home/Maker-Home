{{--
    Did not complete, on a roster (App\Services\Sessions\RosterCompletion, EVT-10), in the layout of the roster
    it was opened from ($layout). It is a form's own page (<x-modal-page>): the person's sheet opens it in
    the modal, and it is a page of its own with script off. The person's name ($name) under the title, the
    note, required, and Save, which sends it to $action as a PUT with the version tag of the person's row of
    the roster ($etag). A refused form is drawn again with the server's words and the note as it was typed
    ($typed). Where the roster could not be read ($readRefused) the server's words stand in the form's place.
--}}
<x-dynamic-component :component="$layout" :title="$title" width="reading">
    @if ($readRefused !== null)
        <x-page-header :title="$title" :back="$back" back-label="Roster" />
        <div data-testid="notCompletedRefused"><x-refusal :refusal="$readRefused" /></div>
    @else
        <x-modal-page :title="$title" id="notCompleted" testid="notCompletedForm" save="Save" method="put"
                      :back="$back" :action="$action" :refusal="$refusal" :etag="$etag ?? ''">
            <x-slot:line>{{ $name }}</x-slot:line>
            <x-field :field="$field" id="notCompleted-note" label="Note for whoever teaches them next: why, and what is left to do" type="textarea" rows="4"
                     :value="$typed" :maxlength="$longest" required :error="$refusal?->concerns($field) === true ? $refusal->fields[$field] : null" />
        </x-modal-page>
    @endif
</x-dynamic-component>
