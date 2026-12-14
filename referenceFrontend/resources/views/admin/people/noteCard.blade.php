{{--
    The Notes card of a person's page, in its Details section (App\Http\Controllers\Admin\People\PersonDetailsReader,
    ADM-2): the note admins keep on the person, one plain box inside the page's one form, saved by the head's
    Save (setPersonNote, App\Http\Controllers\Admin\People\ChangePerson). The person never sees it, and the
    portal never draws it. It carries the note as it was drawn ($noteDrawn) and the note's own version tag
    ($noteTag), so a save sends the note only where it was typed otherwise, with its own tag. The box is drawn
    disabled with the kit's sentence where the caller may not set the note ($mayEditNote), and empty where they
    may not read it ($mayReadNote). A refused read ($note a refusal) is drawn in its place. A new person's page
    draws it empty in its own form ($noteForm), and the note is sent with the person.
--}}
@use('App\Http\Controllers\Admin\People\PersonDetailsReader')
@use('App\Http\Controllers\Admin\People\PersonInput')
<x-card title="Notes" id="personNoteTitle" testid="personNote" :level="3">
    @if ($note instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$note" />
    @else
        <input type="hidden" name="{{ PersonInput::DRAWN }}[{{ PersonDetailsReader::NOTE }}]" value="{{ $noteDrawn }}">
        <input type="hidden" name="{{ PersonDetailsReader::NOTE_TAG }}" value="{{ $noteTag }}">
        <x-field :form="$noteForm ?? 'details'" :faults="$faults" :field="PersonDetailsReader::NOTE" api-field="text" label="Note" type="textarea" rows="5" :value="$noteDrawn"
                 :maxlength="PersonDetailsReader::NOTE_MAX_LENGTH" testid="personNoteText"
                 :no-permission="! ($mayReadNote && $mayEditNote)" hide-label />
    @endif
</x-card>
