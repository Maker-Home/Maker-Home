{{--
    The sample note's form (App\Http\Controllers\Kit\ShowInPlaceNote), a form's own page that the kit's
    parts that act in place open in the modal from the note's card: the note, which the sample refuses
    when it is empty, drawn again with the server's words and what was typed. $note is the note as it
    stands and $refusal the refusal its last sending kept.
--}}
@php($typed = old(\App\Http\Controllers\Kit\SendInPlaceSample::NOTE))
<x-layouts.portal title="Edit the note" width="reading">
    <x-modal-page title="Edit the note" id="inPlaceNoteForm" testid="inPlaceNoteForm" save="Save"
                  :back="route('kit.inPlace', [], false)" :action="route('kit.inPlace.send', ['press' => 'note'], false)" :refusal="$refusal">
        <x-field field="note" id="inPlaceNoteForm-note" label="Note" type="textarea" :value="is_string($typed) ? $typed : $note" :error="$refusal?->concerns('note') === true ? $refusal->fields['note'] : null" />
    </x-modal-page>
</x-layouts.portal>
