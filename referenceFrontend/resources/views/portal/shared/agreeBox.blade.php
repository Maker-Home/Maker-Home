{{--
    The required tick box above the full name on a page that signs an agreement for an adult
    (App\Support\Portal\AgreementTick): "I have read this and I agree." $form is the form's name on its
    page; $agreeLabel, where given, is said in place of those words. The box is marked when its form was refused
    for it, and is put back ticked after a refusal of the same form for anything else.
--}}
@use('App\Support\Portal\AgreementTick')
@php
    $tickId = $form.'-'.AgreementTick::FIELD;
    $tickFault = $faults->fieldFor($form, AgreementTick::FIELD);
    $ticked = $faults->form === $form && old(AgreementTick::FIELD) === AgreementTick::TICKED;
@endphp
<div class="mb-3">
    <label class="form-check" for="{{ $tickId }}">
        <input @class(['form-check-input', 'is-invalid' => $tickFault !== null]) type="checkbox" id="{{ $tickId }}" name="{{ AgreementTick::FIELD }}" value="{{ AgreementTick::TICKED }}" required
               @checked($ticked) @if ($tickFault !== null) aria-invalid="true" aria-describedby="{{ $tickId }}-error" @endif data-testid="agreementTick">
        <span class="form-check-label">{{ $agreeLabel ?? AgreementTick::LABEL }}</span>
    </label>
    @if ($tickFault !== null)
        <div class="invalid-feedback d-block" id="{{ $tickId }}-error">{{ $tickFault }}</div>
    @endif
</div>
