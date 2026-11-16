{{--
    The question every agreement form asks (App\Http\Controllers\Admin\Agreements\AgreementInput, AGR-3,
    W-18): whether signatures expire with time, and where they do, the days a signature counts, which
    formFits.js shows only while "yes" is chosen; with script off it always shows. $form is the form's
    name, as its refusal names it, and $days the days the agreement says now, null for signatures that
    never expire, so "no" is chosen to start with for a new agreement and for one that never expires.
--}}
@use('App\Http\Controllers\Admin\Agreements\AgreementInput')
@php
    $typed = $faults->form === $form;
    $expires = (string) ($typed ? old(AgreementInput::EXPIRES, 'no') : ($days === null ? 'no' : 'yes'));
@endphp
<fieldset class="mb-3">
    <legend class="form-label">Do signatures expire?</legend>
    <label class="form-check">
        <input class="form-check-input" type="radio" name="{{ AgreementInput::EXPIRES }}" value="no" @checked($expires !== 'yes')>
        <span class="form-check-label">No, a signature counts for good</span>
    </label>
    <label class="form-check">
        <input class="form-check-input" type="radio" name="{{ AgreementInput::EXPIRES }}" value="yes" @checked($expires === 'yes')>
        <span class="form-check-label">Yes, after a number of days</span>
    </label>
    <div class="form-hint">Most agreements do not expire. Choose yes only where a person must sign again after a time.</div>
    <div class="mt-2" data-mh-shown-when="{{ AgreementInput::EXPIRES }}:yes">
        @include('admin.shared.field', ['form' => $form, 'field' => AgreementInput::DAYS, 'name' => AgreementInput::DAYS, 'label' => 'Days a signature counts', 'type' => 'number', 'autocomplete' => 'off', 'value' => $days === null ? '' : (string) $days, 'hint' => 'A person is current while their signature is younger than this. A change counts for every signature, old ones too.'])
    </div>
</fieldset>
