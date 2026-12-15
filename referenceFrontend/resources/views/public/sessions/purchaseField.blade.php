{{--
    One field of the nonmember's form on a session's panel (public/sessions/nonmemberSide.blade.php), marked
    where the server's refusal of that form names it (App\Support\Admin\FormFaults). $field is the field as
    the operation names it (children.0.name), $name the input's name (children[0][name]) and $label what
    it says. What was typed comes back after the form was refused or asked one more row for a child.
    Optional: $type, $width (App\Enums\FieldWidth's value, the whole width where none is given), $autocomplete,
    $hint, and $form, the form's name, which marks its fields and makes their ids its own
    (NonmemberSide::START_FORM by default).
--}}
@php
    $form ??= \App\Http\Controllers\Public\Sessions\NonmemberSide::START_FORM;
    $entered = old($field, '');
@endphp
<x-field :field="$field" :name="$name" :id="$form.'-'.str_replace(['.', '[', ']'], '-', $field)" :label="$label" :type="$type ?? 'text'" :width="$width ?? 'full'" :value="is_scalar($entered) ? (string) $entered : ''"
         :autocomplete="$autocomplete ?? 'off'" :hint="$hint ?? null" :error="$faults->fieldFor($form, $field)" />
