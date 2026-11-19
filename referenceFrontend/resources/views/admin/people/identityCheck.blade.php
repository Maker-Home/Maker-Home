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
    $chosen = $faults->form === $form ? old('documentType') : null;
    $typeFault = $faults->fieldFor($form, 'documentType');
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="identityCheck" testid="identityCheckForm" save="Save"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.identityChecks.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if (! $locked)
            <input type="hidden" name="{{ PersonInput::DRAWN }}[legalName]" value="{{ $person->legalName ?? '' }}">
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'legalName', 'name' => 'legalName', 'testid' => 'legalName', 'label' => PersonNames::LEGAL_LABEL, 'autocomplete' => 'off', 'maxlength' => PersonNames::MAX_LENGTH, 'value' => $person->legalName ?? '', 'disabled' => $locked,
            'hint' => $locked ? 'An earlier ID check accepted this name. An admin who may correct names changes it.' : 'Check that the ID shows this name. Correct it here if it differs. After you save, only an admin who may correct names changes it.'])
        <div class="mb-3">
            <label class="form-label required" for="identityCheck-documentType">Document type</label>
            <select @class(['form-select', 'is-invalid' => $typeFault !== null]) id="identityCheck-documentType" name="documentType" required data-testid="documentType"
                    @if ($typeFault !== null) aria-invalid="true" aria-describedby="identityCheck-documentType-error" @endif>
                @foreach ($types as $value => $words)
                    <option value="{{ $value }}" @selected($chosen === $value)>{{ $words }}</option>
                @endforeach
            </select>
            @if ($typeFault !== null)
                <div class="invalid-feedback" id="identityCheck-documentType-error">{{ $typeFault }}</div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
