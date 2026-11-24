{{--
    Who sees a person's value of a profile field, and whether a member may show it in the website
    directory (MEM-13), as New field and Edit both ask them. $form is the form's name, $visibility the
    choice drawn (null for none) and $inDirectory whether the tick is drawn ticked; after a refusal of this
    form, what was sent comes back. The tick is drawn disabled, with the words that say why, while Admins
    only is chosen (data-mh-enabled-when, public/assets/formFits.js); with script off it stands enabled, and
    the API's refusal of it is drawn on it.
--}}
@use('App\Support\Admin\ProfileFieldWords')
@php
    $sentBack = $faults->form === $form;
    $chosen = $sentBack ? old('visibility', '') : ($visibility ?? '');
    $ticked = $sentBack ? old('inWebsiteDirectory') === '1' : $inDirectory;
    $visibilityFault = $faults->fieldFor($form, 'visibility');
    $directoryFault = $faults->fieldFor($form, 'inWebsiteDirectory');
@endphp
<div class="mb-3" data-testid="profileFieldVisibility">
    <div class="form-label required" aria-hidden="true">Visible to</div>
    <x-choices name="visibility" :id="$form.'-visibility'" label="Visible to" :choices="ProfileFieldWords::VISIBLE_TO" :value="is_string($chosen) ? $chosen : ''" stacked />
    @if ($visibilityFault !== null)
        <div class="invalid-feedback d-block" id="{{ $form }}-visibility-error">{{ $visibilityFault }}</div>
    @endif
</div>
<fieldset class="mb-3" data-mh-enabled-when="visibility:name profile" data-testid="profileFieldDirectory">
    <legend class="visually-hidden">Website directory</legend>
    <label class="form-check">
        <input @class(['form-check-input', 'is-invalid' => $directoryFault !== null]) type="checkbox" name="inWebsiteDirectory" value="1" @checked($ticked)
               aria-describedby="{{ $form }}-directoryWhy{{ $directoryFault !== null ? ' '.$form.'-directory-error' : '' }}">
        <span class="form-check-label">{{ ProfileFieldWords::DIRECTORY_TICK }}</span>
    </label>
    <div class="form-hint" id="{{ $form }}-directoryWhy" data-mh-disabled-words hidden>{{ ProfileFieldWords::DIRECTORY_ADMIN_ONLY }}</div>
    @if ($directoryFault !== null)
        <div class="invalid-feedback d-block" id="{{ $form }}-directory-error">{{ $directoryFault }}</div>
    @endif
</fieldset>
