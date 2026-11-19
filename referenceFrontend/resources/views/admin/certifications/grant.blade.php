{{--
    Granting a person a certification by hand (App\Http\Controllers\Admin\Certifications\
    ShowGrantCertification, CERT-4): $person is the person it is for, and $certifications those the API gave
    that may be granted by hand and are not deleted, with $certificationsRefusal where it refused. The
    certification is a choice, $chosen to start with where the form was opened from a certification's page,
    which it then goes back to and Cancel leads to, and otherwise the person's Access tab; then the note of what the one-to-one check covered, which is plain text
    wherever it is shown. $idempotencyKey is the key the form sends, so a second press grants once. It is a
    form's own page (<x-modal-page>): the person's Access tab opens it in a modal.
--}}
@use('App\Http\Controllers\Admin\Certifications\GrantCertification')
@use('App\Http\Controllers\Admin\Certifications\ShowGrantCertification')
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = GrantCertification::FORM;
    $typed = $faults->form === $form;
    $picked = (string) ($typed ? old('certificationId', $chosen ?? '') : ($chosen ?? ''));
    $fromCertification = $chosen !== null;
@endphp
<x-layouts.admin :title="ShowGrantCertification::TITLE" width="reading">
    <x-modal-page :title="ShowGrantCertification::TITLE" id="grantCertification" testid="grantCertificationForm" save="Grant it"
                  :back="$fromCertification ? route('admin.certifications.show', ['certificationId' => $chosen]) : route('admin.people.access', ['personId' => $person->id])"
                  :action="route('admin.people.certifications.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}. Grant it after a one-to-one check. A holder who is due for renewal is renewed.</x-slot:line>
        @if ($certificationsRefusal !== null)
            <x-refusal :refusal="$certificationsRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($fromCertification)
            <input type="hidden" name="{{ GrantCertification::FROM_CERTIFICATION }}" value="1">
        @endif
        <div class="mb-3">
            <label class="form-label required" for="grantCertificationId">Certification</label>
            @if ($certifications === [])
                <p class="text-secondary mb-0" data-testid="noCertificationsToGrant">No certification you may grant is granted by hand.</p>
            @else
                <select @class(['form-select', 'is-invalid' => $faults->fieldFor($form, 'certificationId') !== null]) id="grantCertificationId" name="certificationId" required>
                    <option value="">Choose a certification</option>
                    @foreach ($certifications as $certification)
                        <option value="{{ $certification->id }}" @selected($picked === $certification->id)>{{ $certification->name }} ({{ CertificationWords::validity($certification->validityDays) }})</option>
                    @endforeach
                </select>
            @endif
            @if ($faults->fieldFor($form, 'certificationId') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'certificationId') }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Note', 'type' => 'textarea', 'required' => true, 'hint' => 'What the check covered, such as Showed safe start-up and shut-down.'])
    </x-modal-page>
</x-layouts.admin>
