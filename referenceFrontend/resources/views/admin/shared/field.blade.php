{{--
    One text field of an admin form, marked when the API's refusal of its form names it. $field is the
    field as the operation names it (postalAddress.city), $name the input's name (postalAddress[city]);
    what was entered comes back after a refusal of this form, and of no other. Optional: $type, $required, $hint, $autocomplete,
    $value (what the record holds now), $placeholder (what an empty field shows), $maxlength (the most characters it takes), $testid (the input's data-testid), $readonly, $disabled (drawn and not sent, as a field another system is in charge of),
    $noPermission (drawn disabled with its value and not sent, for a person who lacks the permission to change it, with the kit's
    one sentence as its hint in place of any hint given: docs/codingStandards.md, Pages), $rows (a textarea's lines, 3 unless given), and $apiField where the operation's field is not the
    one typed (a grace period typed in days and sent in seconds).
--}}
@php
    $inputId = $form.'-'.str_replace(['.', '[', ']'], '-', $field);
    $fault = $faults->fieldFor($form, $apiField ?? $field);
    $entered = $faults->form === $form ? old($field, $value ?? '') : ($value ?? '');
    $entered = is_scalar($entered) ? (string) $entered : '';
    $noPermission = (bool) ($noPermission ?? false);
    $off = $noPermission || ($disabled ?? false);
    $hintText = $noPermission ? \App\Support\Kit\NoPermission::WORDS : ($hint ?? null);
    $describedBy = trim(($hintText !== null ? $inputId.'-hint ' : '').($fault !== null ? $inputId.'-error' : ''));
@endphp
<div class="mb-3">
    <label @class(['form-label', 'required' => $required ?? false]) for="{{ $inputId }}">{{ $label }}</label>
    @if (($type ?? 'text') === 'textarea')
        <textarea @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $name }}" rows="{{ (int) ($rows ?? 3) }}"
                  @if (isset($maxlength)) maxlength="{{ (int) $maxlength }}" @endif
                  @if ($required ?? false) required @endif @if ($readonly ?? false) readonly @endif @if ($off) disabled @endif
                  @if ($fault !== null) aria-invalid="true" @endif
                  @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>{{ $entered }}</textarea>
    @else
        <input type="{{ $type ?? 'text' }}" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $name }}"
               value="{{ $entered }}" @if (isset($autocomplete)) autocomplete="{{ $autocomplete }}" @endif
               @if (isset($placeholder)) placeholder="{{ $placeholder }}" @endif
               @if (isset($maxlength)) maxlength="{{ (int) $maxlength }}" @endif
               @if (isset($testid)) data-testid="{{ $testid }}" @endif
               @if ($required ?? false) required @endif @if ($readonly ?? false) readonly @endif @if ($off) disabled @endif
               @if ($fault !== null) aria-invalid="true" @endif
               @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
    @endif
    @if ($hintText !== null)
        <div class="form-hint" id="{{ $inputId }}-hint">{{ $hintText }}</div>
    @endif
    @if ($fault !== null)
        <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
    @endif
</div>
