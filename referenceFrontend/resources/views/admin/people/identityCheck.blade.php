{{--
    Check ID (App\Http\Controllers\Admin\People\ShowRecordIdentityCheck, MEM-13, MEM-18): $person is whose
    ID is checked, $title the form's title, $types the document types with their words, and
    $idempotencyKey the key the form sends, so a second press records no second check. Legal name is filled
    with the name on record, and the form carries it as it was drawn, so a name is sent only where it was
    changed; where an ID check already accepted the name it is drawn disabled with its value and not sent.
    Document type is the shared list of the types a check is made on. It is a form's own page
    (<x-modal-page>): the person's page opens it in a modal, and it is a page of its own with script off. A
    refusal comes back here in the server's words, at the field it names, with what was chosen.
--}}
@use('App\Http\Controllers\Admin\People\PersonInput')
@use('App\Http\Controllers\Admin\People\RecordIdentityCheck')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\PersonNames')
@php
    $form = RecordIdentityCheck::FORM;
    $locked = $person->legalNameLocked === true;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="recordIdentityCheck" :title="$title" id="identityCheck" testid="identityCheckForm" save="Record"
                  :back="route('admin.people.show', ['personId' => $person->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])"
                  :action="route('admin.people.identityChecks.store', ['personId' => $person->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])"
                  :refusal="$faults->refusalFor($form)">
        @foreach (\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if (! $locked)
            <input type="hidden" name="{{ PersonInput::DRAWN }}[legalName]" value="{{ $person->legalName ?? '' }}">
        @endif
        <x-field :form="$form" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" width="long" :value="$person->legalName ?? ''" :hint="$locked ? 'An earlier ID check accepted this name. An admin who may correct names changes it.' : 'Check that the ID shows this name. Correct it here if it differs. Once it is recorded, only an admin who may correct names changes it.'" testid="legalName" autocomplete="off" :maxlength="PersonNames::MAX_LENGTH" :disabled="$locked" />
        <x-field :form="$form" :faults="$faults" field="documentType" label="Document type" type="select" :options="$types" required testid="documentType" />
    </x-modal-page>
</x-layouts.admin>
