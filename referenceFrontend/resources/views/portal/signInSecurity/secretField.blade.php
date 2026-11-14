{{--
    One field of a portal security form that takes a sign-in secret: a password, a code or a recovery code
    (App\Support\SecretFields names each). It is always drawn empty, after a refusal too, and marked when
    the refusal of its form names it (App\Support\Admin\FormFaults). $form is the form's name, $field the
    input's name, $label what it is called; optional: $type, $autocomplete, $inputmode and $hint.
--}}
@php
    $inputId = $form.'-'.$field;
    $fault = $faults->fieldFor($form, $field);
    $hintText = $hint ?? null;
    $describedBy = trim(($hintText !== null ? $inputId.'-hint ' : '').($fault !== null ? $inputId.'-error' : ''));
@endphp
<div class="mb-3">
    <label class="form-label" for="{{ $inputId }}">{{ $label }}</label>
    <input type="{{ $type ?? 'password' }}" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $field }}"
           value="" autocomplete="{{ $autocomplete ?? 'off' }}" spellcheck="false"
           @isset($inputmode) inputmode="{{ $inputmode }}" @endisset
           @if ($fault !== null) aria-invalid="true" @endif
           @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
    @if ($hintText !== null)
        <div class="form-hint" id="{{ $inputId }}-hint">{{ $hintText }}</div>
    @endif
    @if ($fault !== null)
        <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
    @endif
</div>
