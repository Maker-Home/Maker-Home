{{--
    The sample note's form (App\Http\Controllers\Kit\ShowInPlaceNote), a form's own page that the kit's
    parts that act in place open in the modal from the note's card: the note, which the sample refuses
    when it is empty, drawn again with the server's words and what was typed. $note is the note as it
    stands and $refusal the refusal its last sending kept.
--}}
@php($typed = old(\App\Http\Controllers\Kit\SendInPlaceSample::NOTE))
<x-layouts.portal title="Edit the note" width="reading">
    <x-modal-page title="Edit the note" id="inPlaceNoteForm" testid="inPlaceNoteForm" save="Save the note"
                  :back="route('kit.inPlace', [], false)" :action="route('kit.inPlace.send', ['press' => 'note'], false)" :refusal="$refusal">
        <div class="mb-3">
            <label class="form-label" for="inPlaceNoteForm-note">Note</label>
            <textarea @class(['form-control', 'is-invalid' => $refusal?->concerns('note') === true]) id="inPlaceNoteForm-note" name="note" rows="3"
                      @if ($refusal?->concerns('note') === true) aria-invalid="true" aria-describedby="inPlaceNoteForm-note-error" @endif>{{ is_string($typed) ? $typed : $note }}</textarea>
            @if ($refusal?->concerns('note') === true)
                <div class="invalid-feedback d-block" id="inPlaceNoteForm-note-error">{{ $refusal->fields['note'] }}</div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.portal>
