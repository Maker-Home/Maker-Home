{{--
    Record an affiliation (App\Http\Controllers\Admin\Affiliations\ShowRecordAffiliation, MEM-23): $person is who holds it,
    $title the form's title, $types the types not retired by id, and $idempotencyKey the key the form sends,
    so a second press records no second affiliation. Type is required, and Runs out, the day the document shows
    it runs out, is required. Nothing of the document is asked. It is a form's own page (<x-modal-page>): the
    person's page opens it in a modal, and it is a page of its own with script off. A refusal comes back here
    in the server's words, at the field it names, with what was chosen.
--}}
@use('App\Http\Controllers\Admin\Affiliations\RecordAffiliation')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = RecordAffiliation::FORM;
    $list = \App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request());
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="recordAffiliation" :title="$title" id="recordAffiliation" testid="recordAffiliationForm" save="Record"
                  :back="route('admin.people.show', ['personId' => $person->id, ...$list])"
                  :action="route('admin.people.affiliations.store', ['personId' => $person->id, ...$list])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>Look at the document that shows it, then record its type and the day it runs out. Nothing of the document is kept.</x-slot:line>
        @foreach ($list as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($types === [])
            <x-empty testid="noAffiliationTypes">No affiliation type is set up yet. An admin adds one under Affiliations.</x-empty>
        @endif
        <x-field :form="$form" :faults="$faults" field="affiliationTypeId" label="Type" type="select" :options="$types" required testid="affiliationType" />
        <x-field :form="$form" :faults="$faults" field="runsOutOn" label="Runs out" type="date" width="short" required testid="runsOutOn" />
    </x-modal-page>
</x-layouts.admin>
