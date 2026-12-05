{{--
    One field of a portal security form that takes a sign-in secret: a password, a code or a recovery code
    (App\Support\SecretFields names each). It is always drawn empty, after a refusal too, and marked when
    the refusal of its form names it (App\Support\Admin\FormFaults). $form is the form's name, $field the
    input's name, $label what it is called; optional: $type, $autocomplete, $inputmode and $hint.
--}}
<x-field :field="$field" :id="$form.'-'.$field" :label="$label" :type="$type ?? 'password'" width="medium" value="" :autocomplete="$autocomplete ?? 'off'" spellcheck="false" :inputmode="$inputmode ?? null"
         :hint="$hint ?? null" :error="$faults->fieldFor($form, $field)" />
