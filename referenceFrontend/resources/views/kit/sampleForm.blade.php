{{--
    The sample form's own page (App\Http\Controllers\Kit\ShowSampleForm), which the component page opens
    in the modal: a name, which the sample refuses when it is empty, a question with a few answers and a
    note. $refusal is the refusal its last sending kept, drawn in the form with what was typed put back.
--}}
@php($old = old('kept'))
<x-layouts.public title="A sample form">
    <x-modal-page title="A sample form" id="sampleForm" testid="sampleForm" save="Save the sample"
                  :back="route('kit.components')" :action="route('kit.modal.save')" :refusal="$refusal">
        <x-slot:line>Nothing is kept: it shows how a form is added or changed in a modal.</x-slot:line>
        <div class="mb-3">
            <label class="form-label" for="sampleForm-name">Name</label>
            <input type="text" @class(['form-control', 'is-invalid' => $refusal?->concerns('name') === true]) id="sampleForm-name" name="name" value="{{ is_string(old('name')) ? old('name') : '' }}" autocomplete="off"
                   @if ($refusal?->concerns('name') === true) aria-invalid="true" aria-describedby="sampleForm-name-error" @endif>
            @if ($refusal?->concerns('name') === true)
                <div class="invalid-feedback d-block" id="sampleForm-name-error">{{ $refusal->fields['name'] }}</div>
            @endif
        </div>
        <x-choices name="kept" id="sampleForm-kept" label="How long it is kept" class="mb-3"
                   :choices="['week' => 'A week', 'month' => 'A month', 'year' => 'A year']" :value="is_string($old) ? $old : 'month'" />
        <div class="mb-3">
            <label class="form-label" for="sampleForm-note">A note</label>
            <textarea class="form-control" id="sampleForm-note" name="note" rows="3">{{ is_string(old('note')) ? old('note') : '' }}</textarea>
        </div>
    </x-modal-page>
</x-layouts.public>
