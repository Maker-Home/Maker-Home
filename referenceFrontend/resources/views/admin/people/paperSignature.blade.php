{{--
    Recording an agreement signed on paper (App\Http\Controllers\Admin\People\ShowRecordPaperSignature,
    AGR-7): $person is whom it is for, $agreements the agreements the API gave, with $agreementsRefusal
    where it refused, and $idempotencyKey the key the form sends, so a second press records no second
    signature. The version is typed, since the paper may carry an earlier one; the hint names each
    agreement's current version. Who signed is asked only of a person with a guardian on record: the
    person, or one of their guardians. The scan is sent as a file. It is a form's own page
    (<x-modal-page>): the person's page opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\People\RecordPaperSignature')
@use('App\Http\Controllers\Admin\People\ShowRecordPaperSignature')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = RecordPaperSignature::FORM;
    $chosen = $faults->form === $form ? old('agreementKey') : null;
    $chosen = is_string($chosen) ? $chosen : (count($agreements) === 1 ? $agreements[0]->key : null);
    $signer = $faults->form === $form ? old('guardianPersonId') : null;
    $versions = implode(', ', array_map(static fn ($agreement): string => $agreement->name.' '.$agreement->currentVersion->number, $agreements));
    $scanFault = $faults->fieldFor($form, RecordPaperSignature::FILE_FIELD);
    $agreementFault = $faults->fieldFor($form, 'agreementKey');
    $signerFault = $faults->fieldFor($form, 'guardianPersonId');
@endphp
<x-layouts.admin :title="ShowRecordPaperSignature::TITLE">
    <x-modal-page :title="ShowRecordPaperSignature::TITLE" id="paperSignature" testid="paperSignatureForm" save="Record it" files
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.paperSignatures.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}. A signature is never changed or removed once it is recorded.</x-slot:line>
        @if ($agreementsRefusal !== null)
            <x-refusal :refusal="$agreementsRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div class="mb-3">
            <label class="form-label required" for="paperSignature-agreementKey">Agreement</label>
            <select @class(['form-select', 'is-invalid' => $agreementFault !== null]) id="paperSignature-agreementKey" name="agreementKey" required
                    @if ($agreementFault !== null) aria-invalid="true" aria-describedby="paperSignature-agreementKey-error" @endif>
                @if (count($agreements) !== 1)
                    <option value="">Choose an agreement</option>
                @endif
                @foreach ($agreements as $agreement)
                    <option value="{{ $agreement->key }}" @selected($chosen === $agreement->key)>{{ $agreement->name }}</option>
                @endforeach
            </select>
            @if ($agreementFault !== null)
                <div class="invalid-feedback" id="paperSignature-agreementKey-error">{{ $agreementFault }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'versionNumber', 'name' => 'versionNumber', 'label' => 'Version', 'type' => 'number', 'required' => true, 'autocomplete' => 'off',
            'value' => count($agreements) === 1 ? (string) $agreements[0]->currentVersion->number : '',
            'hint' => $versions === '' ? 'The version printed on the paper.' : 'The version printed on the paper. Current versions: '.$versions.'.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'signedOn', 'name' => 'signedOn', 'label' => 'Date signed', 'type' => 'date', 'required' => true, 'autocomplete' => 'off', 'hint' => 'Today or earlier.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'nameAsSigned', 'name' => 'nameAsSigned', 'label' => 'Name as signed', 'required' => true, 'autocomplete' => 'off', 'hint' => 'As it is written on the paper.'])
        @if (is_array($person->guardians) && $person->guardians !== [])
            <div class="mb-3">
                <label class="form-label" for="paperSignature-guardianPersonId">Signed by</label>
                <select @class(['form-select', 'is-invalid' => $signerFault !== null]) id="paperSignature-guardianPersonId" name="guardianPersonId"
                        aria-describedby="paperSignature-guardianPersonId-hint{{ $signerFault !== null ? ' paperSignature-guardianPersonId-error' : '' }}" @if ($signerFault !== null) aria-invalid="true" @endif>
                    <option value="">{{ $person->displayName }}</option>
                    @foreach ($person->guardians as $guardian)
                        <option value="{{ $guardian->id }}" @selected($signer === $guardian->id)>{{ $guardian->name }}, guardian</option>
                    @endforeach
                </select>
                <div class="form-hint" id="paperSignature-guardianPersonId-hint">For a person under 18, the guardian who signed.</div>
                @if ($signerFault !== null)
                    <div class="invalid-feedback" id="paperSignature-guardianPersonId-error">{{ $signerFault }}</div>
                @endif
            </div>
        @endif
        <div class="mb-0">
            <label class="form-label required" for="paperSignature-scan">Scan</label>
            <input type="file" @class(['form-control', 'is-invalid' => $scanFault !== null]) id="paperSignature-scan" name="{{ RecordPaperSignature::FILE_FIELD }}" required
                   accept="application/pdf,image/jpeg,image/png" aria-describedby="paperSignature-scan-hint{{ $scanFault !== null ? ' paperSignature-scan-error' : '' }}" @if ($scanFault !== null) aria-invalid="true" @endif>
            <div class="form-hint" id="paperSignature-scan-hint">A PDF, JPEG or PNG of the signed paper. It cannot be replaced later.</div>
            @if ($scanFault !== null)
                <div class="invalid-feedback" id="paperSignature-scan-error">{{ $scanFault }}</div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
