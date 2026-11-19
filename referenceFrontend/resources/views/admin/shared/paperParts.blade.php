{{--
    The two parts of a paper form of a person under 18 (docs/design.md AGR-8), drawn inside the forms that
    record paper (admin.people.paperSignature, portal.onboarding.paperSignature): "The member's signature",
    the name the person wrote, and "A parent or guardian's signature", a guardian on record chosen among
    $guardians or one not on record, with the name they wrote. Either part may be left empty, where the
    paper carries only the other. $form is the form's name on its page; what was entered comes back after
    a refusal of this form, at the field the refusal names. The form marks itself a minor's with the field
    `minor`, so its press sends the two parts.
--}}
@php
    $signer = $faults->form === $form ? old('guardianPersonId') : null;
    $signerFault = $faults->fieldFor($form, 'guardianPersonId');
@endphp
<input type="hidden" name="minor" value="1">
<fieldset class="mb-3" data-testid="paperMemberPart">
    <legend class="form-label fw-bold">The member's signature</legend>
    @include('admin.shared.field', ['form' => $form, 'field' => 'nameAsSigned', 'name' => 'nameAsSigned', 'label' => 'Name as signed', 'autocomplete' => 'off', 'testid' => 'nameAsSigned',
        'hint' => 'As it is written on the paper. Leave it empty where only a parent or guardian signed.'])
</fieldset>
<fieldset class="mb-3" data-testid="paperGuardianPart">
    <legend class="form-label fw-bold">A parent or guardian's signature</legend>
    <div class="mb-3">
        <label class="form-label" for="{{ $form }}-guardianPersonId">Parent or guardian</label>
        <select @class(['form-select', 'is-invalid' => $signerFault !== null]) id="{{ $form }}-guardianPersonId" name="guardianPersonId" data-testid="guardianPersonId"
                @if ($signerFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-guardianPersonId-error" @endif>
            <option value="">Not on record</option>
            @foreach ($guardians as $guardian)
                <option value="{{ $guardian->id }}" @selected($signer === $guardian->id)>{{ $guardian->name }}</option>
            @endforeach
        </select>
        @if ($signerFault !== null)
            <div class="invalid-feedback" id="{{ $form }}-guardianPersonId-error">{{ $signerFault }}</div>
        @endif
    </div>
    @include('admin.shared.field', ['form' => $form, 'field' => 'guardianNameAsSigned', 'name' => 'guardianNameAsSigned', 'label' => 'Name as signed', 'autocomplete' => 'off', 'testid' => 'guardianNameAsSigned',
        'hint' => 'As it is written on the paper. Leave it empty where the member signed alone.'])
</fieldset>
