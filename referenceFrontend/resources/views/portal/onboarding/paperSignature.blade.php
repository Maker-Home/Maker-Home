{{--
    Record paper signature, step 1 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowRecordPaperSignature,
    MEM-22, AGR-7), a form's own page (<x-modal-page>) that the person's page opens in the modal, made
    for a phone. Agreement is a choice among $agreements, those the person is not current in, each sent
    at its current version; Signed on is $today; Name as signed is as written on the paper; and Signed by,
    drawn only where the person has guardians on record ($guardians), is the person or one of them, by
    display name. $idempotencyKey is the key the form sends, so a second press records no second
    signature. A refusal comes back here in the server's words, at the field it names, with what was typed.
--}}
@use('App\Http\Controllers\Portal\Onboarding\RecordPaperSignature')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = RecordPaperSignature::FORM;
    $refused = $faults->form === $form;
    $chosen = $refused ? old('agreementKey') : null;
    $chosen = is_string($chosen) ? $chosen : (count($agreements) === 1 ? $agreements[0]->agreementKey : null);
    $signer = $refused ? old('guardianPersonId') : null;
    $agreementFault = $faults->fieldFor($form, 'agreementKey');
    $signerFault = $faults->fieldFor($form, 'guardianPersonId');
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="paperSignature" testid="paperSignatureForm" save="Record it"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}. A signature is never changed or removed once it is recorded.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @foreach ($agreements as $agreement)
            <input type="hidden" name="{{ RecordPaperSignature::VERSIONS }}[{{ $agreement->agreementKey }}]" value="{{ $agreement->currentVersionNumber }}">
        @endforeach
        <div class="mb-3">
            <label class="form-label required" for="{{ $form }}-agreementKey">Agreement</label>
            <select @class(['form-select', 'is-invalid' => $agreementFault !== null]) id="{{ $form }}-agreementKey" name="agreementKey" required data-testid="agreementKey"
                    @if ($agreementFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-agreementKey-error" @endif>
                @if (count($agreements) !== 1)
                    <option value="">Choose an agreement</option>
                @endif
                @foreach ($agreements as $agreement)
                    <option value="{{ $agreement->agreementKey }}" @selected($chosen === $agreement->agreementKey)>{{ $agreement->name }}</option>
                @endforeach
            </select>
            @if ($agreementFault !== null)
                <div class="invalid-feedback" id="{{ $form }}-agreementKey-error">{{ $agreementFault }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'signedOn', 'name' => 'signedOn', 'label' => 'Signed on', 'type' => 'date', 'required' => true, 'autocomplete' => 'off', 'value' => $today, 'testid' => 'signedOn'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'nameAsSigned', 'name' => 'nameAsSigned', 'label' => 'Name as signed', 'required' => true, 'autocomplete' => 'off', 'hint' => 'As it is written on the paper.', 'testid' => 'nameAsSigned'])
        @if ($guardians !== [])
            <div class="mb-3">
                <label class="form-label" for="{{ $form }}-guardianPersonId">Signed by</label>
                <select @class(['form-select', 'is-invalid' => $signerFault !== null]) id="{{ $form }}-guardianPersonId" name="guardianPersonId" data-testid="guardianPersonId"
                        aria-describedby="{{ $form }}-guardianPersonId-hint{{ $signerFault !== null ? ' '.$form.'-guardianPersonId-error' : '' }}" @if ($signerFault !== null) aria-invalid="true" @endif>
                    <option value="">{{ $person->displayName }}</option>
                    @foreach ($guardians as $guardian)
                        <option value="{{ $guardian->id }}" @selected($signer === $guardian->id)>{{ $guardian->name }}, guardian</option>
                    @endforeach
                </select>
                <div class="form-hint" id="{{ $form }}-guardianPersonId-hint">For a person under 18, the guardian who signed.</div>
                @if ($signerFault !== null)
                    <div class="invalid-feedback" id="{{ $form }}-guardianPersonId-error">{{ $signerFault }}</div>
                @endif
            </div>
        @endif
    </x-modal-page>
</x-layouts.portal>
