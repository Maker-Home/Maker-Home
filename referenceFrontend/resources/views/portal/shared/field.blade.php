{{--
    One text field of a portal form, marked when the API's refusal of its form names it
    (App\Support\Admin\FormFaults). $form is the form's name on its page, $field the field as the operation
    names it (postalAddress.city) and $name the input's name (postalAddress[city]); what was entered comes
    back after a refusal of this form, and of no other. Optional: $type, $autocomplete, $hint, $value
    (what the record holds now), $required, $maxlength (the most characters it takes), $max (the latest day
    a date takes) and $disabled (drawn with its value and not sent, as a field the person may no longer change).
--}}
@php
    $inputId = $form.'-'.str_replace(['.', '[', ']'], '-', $field);
    $fault = $faults->fieldFor($form, $field);
    $entered = $faults->form === $form ? old($field, $value ?? '') : ($value ?? '');
    $entered = is_scalar($entered) ? (string) $entered : '';
    $hintText = $hint ?? null;
    $describedBy = trim(($hintText !== null ? $inputId.'-hint ' : '').($fault !== null ? $inputId.'-error' : ''));
@endphp
<div class="mb-3">
    <label @class(['form-label', 'required' => $required ?? false]) for="{{ $inputId }}">{{ $label }}</label>
    <input type="{{ $type ?? 'text' }}" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $name }}"
           value="{{ $entered }}" autocomplete="{{ $autocomplete ?? 'off' }}"
           @if (isset($maxlength)) maxlength="{{ (int) $maxlength }}" @endif
           @if (isset($max)) max="{{ $max }}" @endif
           @if ($required ?? false) required @endif @if ($disabled ?? false) disabled @endif
           @if ($fault !== null) aria-invalid="true" @endif
           @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
    @if ($hintText !== null)
        <div class="form-hint" id="{{ $inputId }}-hint">{{ $hintText }}</div>
    @endif
    @if ($fault !== null)
        <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
    @endif
</div>
