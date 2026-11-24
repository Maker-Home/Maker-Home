{{--
    A profile field's choices (MEM-13), one per line, as New field and Edit both ask them. $form is the
    form's name, $choices the list drawn, $hint the words under it, and $shownWhen, where given, the mark
    that shows it only while Type is a choice type (data-mh-shown-when, public/assets/formFits.js); with
    script off it stands shown, and the frontend sends it only for a choice type. After a refusal of this
    form what was typed comes back, and a refusal that names the choices, or one of them, is drawn on it in
    the API's words.
--}}
@php
    $choicesId = $form.'-choices';
    $sentBack = $faults->form === $form;
    $typed = $sentBack ? old('choices', '') : implode("\n", $choices);
    $choicesFault = null;
    foreach ($faults->refusalFor($form)?->fields ?? [] as $faultName => $faultWords) {
        if ($choicesFault === null && preg_match('/^choices(\.\d+)?$/', (string) $faultName) === 1) {
            $choicesFault = $faultWords;
        }
    }
@endphp
<div class="mb-3" data-testid="profileFieldChoices" @isset($shownWhen) data-mh-shown-when="{{ $shownWhen }}" @endisset>
    <label class="form-label" for="{{ $choicesId }}">Choices</label>
    <textarea @class(['form-control', 'is-invalid' => $choicesFault !== null]) id="{{ $choicesId }}" name="choices" rows="4"
              @if ($choicesFault !== null) aria-invalid="true" @endif
              aria-describedby="{{ $choicesId }}-hint{{ $choicesFault !== null ? ' '.$choicesId.'-error' : '' }}">{{ is_string($typed) ? $typed : '' }}</textarea>
    <div class="form-hint" id="{{ $choicesId }}-hint">{{ $hint }}</div>
    @if ($choicesFault !== null)
        <div class="invalid-feedback" id="{{ $choicesId }}-error">{{ $choicesFault }}</div>
    @endif
</div>
