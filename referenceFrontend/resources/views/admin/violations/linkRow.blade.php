{{--
    One link to evidence of a violation, a row of the repeater in the violation's forms: Web address, an https
    address, as plain text, so the server's words on it are what the person reads (VIO-2). $place is the row's
    place, or the repeater's placeholder in the template of an empty row; $row its values (`address`); $form the
    form's name, whose refusal of the row's field is drawn under it ($faults); $off whether the person may not
    change it, which draws it disabled with the kit's sentence.
--}}
@php($field = \App\Http\Controllers\Admin\Violations\ViolationInput::LINKS.'.'.$place.'.address')
<x-field :field="$field" :id="$form.'-link-'.$place" label="Web address" width="long" :value="$row['address'] ?? ''" :error="$faults->fieldFor($form, $field)" autocomplete="off" inputmode="url" spellcheck="false" placeholder="https://" :no-permission="$off" testid="violationLink" />
