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
    Classes: .mh-choices, .mh-choices--stacked, .mh-choices__set, .mh-choices__choice.
--}}
@props(['name', 'label', 'choices', 'value' => null, 'id' => null, 'stacked' => false, 'disabledChoices' => [], 'hints' => []])
@php($base = $id ?? $name)
<fieldset {{ $attributes->class(['mh-choices', 'mh-choices--stacked' => $stacked]) }}>
    <legend class="{{ $stacked ? 'visually-hidden' : 'form-label' }}">{{ $label }}</legend>
    <div class="mh-choices__set">
        @foreach ($choices as $choiceValue => $choiceLabel)
            <label class="mh-choices__choice" for="{{ $base }}-{{ $loop->index }}">
                @php($choiceMore = (in_array((string) $choiceValue, array_map('strval', $disabledChoices), true) ? ' disabled' : '').(isset($hints[$choiceValue]) ? ' aria-describedby="'.e($base.'-'.$loop->index.'-hint').'"' : ''))
                <input type="radio" id="{{ $base }}-{{ $loop->index }}" name="{{ $name }}" value="{{ $choiceValue }}" @checked((string) $choiceValue === (string) $value){!! $choiceMore !!}>
                <span>{{ $choiceLabel }}</span>
                @if (isset($hints[$choiceValue]))
                    <small class="form-hint d-block" id="{{ $base }}-{{ $loop->index }}-hint">{{ $hints[$choiceValue] }}</small>
                @endif
            </label>
        @endforeach
    </div>
</fieldset>
