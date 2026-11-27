{{--
    A profile field's choices (MEM-13), one per line, as New field and Edit both ask them. $form is the
    form's name, $choices the list drawn, $hint the words under it, and $shownWhen, where given, the mark
    that shows it only while Type is a choice type (data-mh-shown-when, public/assets/formFits.js); with
    script off it stands shown, and the frontend sends it only for a choice type. After a refusal of this
    form what was typed comes back, and a refusal that names the choices, or one of them, is drawn on it in
    the API's words.
--}}
@php
    $choicesFault = null;
    foreach ($faults->refusalFor($form)?->fields ?? [] as $faultName => $faultWords) {
        if ($choicesFault === null && preg_match('/^choices(\.\d+)?$/', (string) $faultName) === 1) {
            $choicesFault = $faultWords;
        }
    }
    $listed = implode("\n", $choices);
@endphp
<div data-testid="profileFieldChoices" @isset($shownWhen) data-mh-shown-when="{{ $shownWhen }}" @endisset>
    <x-field :form="$form" :faults="$faults" field="choices" label="Choices" type="textarea" rows="4" :value="$listed" :hint="$hint" :error="$choicesFault" />
</div>
