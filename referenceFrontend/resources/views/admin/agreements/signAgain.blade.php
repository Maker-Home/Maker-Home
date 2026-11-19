{{--
    The question the form that publishes a version of an agreement asks
    (App\Http\Controllers\Admin\Agreements\AgreementInput, AGR-3): whether everyone who signed an earlier
    version must sign this one, one tick, unticked to start, and where it is ticked the day by which they
    must, which formFits.js shows only while the tick is ticked; with script off it always shows. $form is
    the form's name, as its refusal names it, and $tomorrow the first day the day may be, in the
    organization's time zone. What was typed comes back after a refusal of this form, the tick too.
--}}
@use('App\Http\Controllers\Admin\Agreements\AgreementInput')
@php
    $typed = $faults->form === $form;
    $ticked = $typed && old(AgreementInput::SIGN_AGAIN) === 'yes';
    $day = $typed ? old(AgreementInput::SIGN_AGAIN_BY, '') : '';
    $day = is_string($day) ? $day : '';
    $dayId = $form.'-'.AgreementInput::SIGN_AGAIN_BY;
    $dayFault = $faults->fieldFor($form, AgreementInput::SIGN_AGAIN_BY);
@endphp
<div class="mb-3">
    <label class="form-check">
        <input class="form-check-input" type="checkbox" name="{{ AgreementInput::SIGN_AGAIN }}" value="yes" @checked($ticked) aria-describedby="{{ $form }}-signAgainHint" data-testid="signAgain">
        <span class="form-check-label">Require everyone to sign again</span>
    </label>
    <div class="form-hint" id="{{ $form }}-signAgainHint">Tick it where everyone who signed an earlier version must agree to this one. Leave it unticked for a correction that only matters from now on.</div>
    <div class="mt-2" data-mh-shown-when="{{ AgreementInput::SIGN_AGAIN }}:yes">
        <label class="form-label" for="{{ $dayId }}">By</label>
        <input type="date" @class(['form-control', 'is-invalid' => $dayFault !== null]) id="{{ $dayId }}" name="{{ AgreementInput::SIGN_AGAIN_BY }}" value="{{ $day }}" min="{{ $tomorrow }}"
               data-testid="signAgainBy" aria-describedby="{{ $dayId }}-hint{{ $dayFault !== null ? ' '.$dayId.'-error' : '' }}" @if ($dayFault !== null) aria-invalid="true" @endif>
        <div class="form-hint" id="{{ $dayId }}-hint">From this day a signature of an earlier version no longer counts. Until then it still counts.</div>
        @if ($dayFault !== null)
            <div class="invalid-feedback" id="{{ $dayId }}-error">{{ $dayFault }}</div>
        @endif
    </div>
</div>
