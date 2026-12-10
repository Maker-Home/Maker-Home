{{--
    The sample form's own page (App\Http\Controllers\Kit\ShowSampleForm), which the page of the kit's forms
    opens in the modal: a name, which the sample refuses when it is empty, a question with a few answers and a
    note. $refusal is the refusal its last sending kept, drawn in the form with what was typed put back.
--}}
@php($old = old('kept'))
<x-layouts.public title="A sample form">
    <x-modal-page title="A sample form" id="sampleForm" testid="sampleForm" save="Save"
                  :back="route('kit.group', ['group' => \App\Enums\KitGroup::Forms->value])" :action="route('kit.modal.save')" :refusal="$refusal">
        <x-slot:line>Nothing is kept: it shows how a form is added or changed in a modal.</x-slot:line>
        <x-field field="name" id="sampleForm-name" label="Name" width="long" :value="is_string(old('name')) ? old('name') : ''" autocomplete="off" :error="$refusal?->concerns('name') === true ? $refusal->fields['name'] : null" />
        <x-choices name="kept" id="sampleForm-kept" label="How long it is kept" class="mb-3"
                   :choices="['week' => 'A week', 'month' => 'A month', 'year' => 'A year']" :value="is_string($old) ? $old : 'month'" />
        <x-field field="note" id="sampleForm-note" label="A note" type="textarea" :value="is_string(old('note')) ? old('note') : ''" />
    </x-modal-page>
</x-layouts.public>
