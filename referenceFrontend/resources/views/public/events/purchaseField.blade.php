{{--
    One field of the nonmember's form on an event's panel (public/events/nonmemberSide.blade.php), marked
    where the server's refusal of that form names it (App\Support\Admin\FormFaults). $field is the field as
    the operation names it (children.0.name), $name the input's name (children[0][name]) and $label what
    it says. What was typed comes back after the form was refused or asked one more row for a child.
    Optional: $type, $autocomplete, $hint.
--}}
@php
    $form = \App\Http\Controllers\Public\Events\NonmemberSide::START_FORM;
    $inputId = $form.'-'.str_replace(['.', '[', ']'], '-', $field);
    $fault = $faults->fieldFor($form, $field);
    $entered = old($field, '');
    $entered = is_scalar($entered) ? (string) $entered : '';
    $hintText = $hint ?? null;
    $describedBy = trim(($hintText !== null ? $inputId.'-hint ' : '').($fault !== null ? $inputId.'-error' : ''));
@endphp
<div class="mb-3">
    <label class="form-label" for="{{ $inputId }}">{{ $label }}</label>
    <input type="{{ $type ?? 'text' }}" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $name }}"
           value="{{ $entered }}" autocomplete="{{ $autocomplete ?? 'off' }}"
           @if ($fault !== null) aria-invalid="true" @endif
           @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
    @if ($hintText !== null)
        <div class="form-hint" id="{{ $inputId }}-hint">{{ $hintText }}</div>
    @endif
    @if ($fault !== null)
        <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
    @endif
</div>
