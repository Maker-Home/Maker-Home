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
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="identityCheck" testid="identityCheckForm" save="Save"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if (! $locked)
            <input type="hidden" name="{{ PersonInput::DRAWN }}[legalName]" value="{{ $person->legalName ?? '' }}">
        @endif
        <x-field :form="$form" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" width="long" :value="$person->legalName ?? ''" :hint="$hint" testid="legalName" autocomplete="off" :maxlength="PersonNames::MAX_LENGTH" :disabled="$locked" />
        <x-field :form="$form" :faults="$faults" field="documentType" label="Document type" type="select" :options="$types" required testid="documentType" />
    </x-modal-page>
</x-layouts.portal>
