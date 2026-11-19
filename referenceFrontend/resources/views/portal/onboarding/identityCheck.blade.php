{{--
    Check ID, step 2 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowCheckId, MEM-22, MEM-13,
    MEM-18), a form's own page (<x-modal-page>) that the person's page opens in the modal, made for a
    phone. Legal name stands first, filled with the name on record, with $hint under it: compare it with
    the ID and correct it. The form carries it as it was drawn, so a name is sent only where it was
    changed; where it is locked ($locked) it is drawn disabled with its value, the hint says when an ID
    accepted it, and it is not sent. Document type is the shared list of the types a check is made on
    ($types). $idempotencyKey is the key the form sends, so a second press records no second check. A
    refusal comes back here in the server's words, at the field it names, with what was typed.
--}}
@use('App\Http\Controllers\Admin\People\PersonInput')
@use('App\Http\Controllers\Portal\Onboarding\RecordIdentityCheck')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\PersonNames')
@php
    $form = RecordIdentityCheck::FORM;
    $chosen = $faults->form === $form ? old('documentType') : null;
    $typeFault = $faults->fieldFor($form, 'documentType');
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="identityCheck" testid="identityCheckForm" save="Save"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if (! $locked)
            <input type="hidden" name="{{ PersonInput::DRAWN }}[legalName]" value="{{ $person->legalName ?? '' }}">
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'legalName', 'name' => 'legalName', 'testid' => 'legalName', 'label' => PersonNames::LEGAL_LABEL, 'autocomplete' => 'off', 'maxlength' => PersonNames::MAX_LENGTH, 'value' => $person->legalName ?? '', 'disabled' => $locked, 'hint' => $hint])
        <div class="mb-3">
            <label class="form-label required" for="{{ $form }}-documentType">Document type</label>
            <select @class(['form-select', 'is-invalid' => $typeFault !== null]) id="{{ $form }}-documentType" name="documentType" required data-testid="documentType"
                    @if ($typeFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-documentType-error" @endif>
                @foreach ($types as $value => $words)
                    <option value="{{ $value }}" @selected($chosen === $value)>{{ $words }}</option>
                @endforeach
            </select>
            @if ($typeFault !== null)
                <div class="invalid-feedback" id="{{ $form }}-documentType-error">{{ $typeFault }}</div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.portal>
