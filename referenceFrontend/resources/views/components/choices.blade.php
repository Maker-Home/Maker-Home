{{--
    A question with a few answers, as plain choices side by side and not a dropdown: one radio button
    each, drawn as a segment of one pill, the chosen one filled. `choices` maps each value sent to what
    its choice says, in order; `value` is the one chosen. Each choice is a real radio button, so the
    keyboard, a screen reader and script off all work as for any form.

    `stacked` draws the choices as rows one above the other, each with its radio button in sight and the
    chosen one tinted, as the member's side of the registration panel offers a saved card or another.
    The question (`label`) is then read by a screen reader and not shown, since the rows say it.

    `disabledChoices` lists the values drawn disabled, never left out, as a pricing level sold out; `hints` gives
    a line under a choice, by its value, which its radio button is described by.

    `hint` stands under the question, before the choices. A refusal of the set's field stands under the
    set in the server's words, read as the field's are (`form`, `field` and `faults`, or `error`), and
    each radio button names the hint and the error by aria-describedby. `required` is marked on the
    question and set on each radio button; `disabled` draws the set disabled. `testid` names each radio button `<testid>-<value>` for the tests.
    `hideLabel` keeps the question for a screen reader alone, as a row's heading says it; stacked rows hide
    it unless `hideLabel` is false, where the rows alone do not say it.
    `shownWhen` and `current` stand the set only while a choice of its form fits, as <x-fits> takes them.
    Classes: .mh-choices, .mh-choices--stacked, .mh-choices__set, .mh-choices__choice.
--}}
@props(['name', 'label', 'choices', 'value' => null, 'id' => null, 'stacked' => false, 'disabledChoices' => [], 'hints' => [], 'hint' => null, 'form' => null, 'field' => null, 'faults' => null, 'error' => null, 'required' => false, 'disabled' => false, 'testid' => null, 'hideLabel' => null, 'shownWhen' => null, 'current' => null])
@php
    $base = $id ?? $name;
    $hidden = $hideLabel ?? $stacked;
    $faults ??= \App\Support\Admin\FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class));
    $fault = is_string($error) && $error !== '' ? $error : ($form !== null && $field !== null ? $faults->fieldFor($form, $field) : null);
    $setDescribedBy = trim(($hint !== null ? $base.'-hint ' : '').($fault !== null ? $base.'-error' : ''));
@endphp
<fieldset {{ $attributes->class(['mh-choices', 'mh-choices--stacked' => $stacked]) }}{{ $disabled ? ' disabled' : '' }}{!! \App\Support\Kit\Fits::shownMarks($shownWhen, $current) !!}>
    <legend @class(['visually-hidden' => $hidden, 'form-label' => ! $hidden, 'required' => $required])>{{ $label }}</legend>
    @if ($hint !== null)
        <div class="form-hint mb-2" id="{{ $base }}-hint">{{ $hint }}</div>
    @endif
    <div class="mh-choices__set">
        @foreach ($choices as $choiceValue => $choiceLabel)
            <label class="mh-choices__choice" for="{{ $base }}-{{ $loop->index }}">
                @php($choiceDescribedBy = trim((isset($hints[$choiceValue]) ? $base.'-'.$loop->index.'-hint ' : '').$setDescribedBy))
                @php($choiceMore = (in_array((string) $choiceValue, array_map('strval', $disabledChoices), true) ? ' disabled' : '').($required ? ' required' : '').((string) $choiceValue === (string) $value ? ' checked' : '').($fault !== null ? ' aria-invalid="true"' : '').($testid !== null ? ' data-testid="'.e($testid.'-'.$choiceValue).'"' : '').($choiceDescribedBy !== '' ? ' aria-describedby="'.e($choiceDescribedBy).'"' : ''))
                <input type="radio" id="{{ $base }}-{{ $loop->index }}" name="{{ $name }}" value="{{ $choiceValue }}"{!! $choiceMore !!}>
                <span>{{ $choiceLabel }}</span>
                @if (isset($hints[$choiceValue]))
                    <small class="form-hint d-block" id="{{ $base }}-{{ $loop->index }}-hint">{{ $hints[$choiceValue] }}</small>
                @endif
            </label>
        @endforeach
    </div>
    @if ($fault !== null)
        <div class="invalid-feedback d-block" id="{{ $base }}-error">{{ $fault }}</div>
    @endif
</fieldset>
