{{--
    The field that takes an access card's number (docs/design.md ACC-6, ACC-18), the one every form that
    assigns a card draws: an admin's Assign card and Replace, and onboarding's Assign card. $form is the
    form's name on its page, which names the field's id and reads the refusal's words for `number`; $hint
    is the line under it. The number is a member's secret (App\Support\SecretFields::CARD_NAMES): the field
    is never given a value, not even after a refusal, the browser is asked to keep nothing of it, and it
    is focused, so a desk's card reader types the number into it and its Enter sends the form.
--}}
@use('App\Http\Controllers\Admin\People\AssignAccessCard')
@php
    $numberFault = $faults->fieldFor($form, 'number');
@endphp
<div class="mb-3">
    <label class="form-label required" for="{{ $form }}-number">Card number</label>
    <input type="text" @class(['form-control', 'is-invalid' => $numberFault !== null]) id="{{ $form }}-number" name="{{ AssignAccessCard::NUMBER }}"
           autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" required maxlength="64" autofocus data-testid="cardNumber"
           @if ($numberFault !== null) aria-invalid="true" @endif
           aria-describedby="{{ $form }}-number-hint{{ $numberFault !== null ? ' '.$form.'-number-error' : '' }}">
    <div class="form-hint" id="{{ $form }}-number-hint">{{ $hint }}</div>
    @if ($numberFault !== null)
        <div class="invalid-feedback" id="{{ $form }}-number-error">{{ $numberFault }}</div>
    @endif
</div>
