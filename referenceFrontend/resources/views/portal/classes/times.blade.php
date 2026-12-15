{{--
    The days and the times that suit a person, on a form that asks for a class (docs/design.md EVT-17):
    "Days that suit you", a box for each day from Monday to Sunday, and "Times that suit you", Morning,
    Afternoon and Evening (App\Support\Portal\SessionRequestWords), sent as `weekdays[]` and `timesOfDay[]`
    (App\Http\Controllers\Portal\Classes\SuitingTimes). None ticked means any. After a refusal of this form
    ($form) the boxes come back as they were ticked. $prefix starts the boxes' ids.
--}}
@use('App\Http\Controllers\Portal\Classes\SuitingTimes')
@use('App\Support\Portal\SessionRequestWords')
@php
    $kept = static fn (string $field): array => $faults->form === $form && is_array(old($field)) ? array_values(array_filter(old($field), 'is_string')) : [];
    $groups = [
        [SuitingTimes::WEEKDAYS, 'Days that suit you', SessionRequestWords::WEEKDAYS, 'Days'],
        [SuitingTimes::TIMES, 'Times that suit you', SessionRequestWords::TIMES, 'Times'],
    ];
@endphp
@foreach ($groups as [$field, $legend, $choices, $testid])
    @php($ticked = $kept($field))
    <fieldset class="mb-3" data-testid="{{ $prefix }}{{ $testid }}">
        <legend class="form-label">{{ $legend }}</legend>
        @foreach ($choices as $value => $words)
            <label class="form-check" for="{{ $prefix }}-{{ $value }}">
                <input class="form-check-input" type="checkbox" id="{{ $prefix }}-{{ $value }}" name="{{ $field }}[]" value="{{ $value }}" @checked(in_array($value, $ticked, true))>
                <span class="form-check-label">{{ $words }}</span>
            </label>
        @endforeach
    </fieldset>
@endforeach
