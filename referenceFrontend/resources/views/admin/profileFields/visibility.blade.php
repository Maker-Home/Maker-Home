{{--
    Who sees a person's value of a profile field, and whether a member may show it in the website
    directory (MEM-13), as New field and Edit both ask them. $form is the form's name, $visibility the
    choice drawn (null for none) and $inDirectory whether the tick is drawn ticked; after a refusal of this
    form, what was sent comes back. The tick is drawn disabled, with the words that say why, while Admins
    only is chosen (data-mh-enabled-when, public/assets/formFits.js); with script off it stands enabled, and
    the API's refusal of it is drawn on it.

    Edit gives $valueCount, how many people have a value: while it is above none, the classes more people
    see than the field's own ($visibility) are drawn disabled, with the words that say why, since the API
    refuses them (R480). The choices are drawn as the kit's stacked choices (<x-choices stacked>) draw
    theirs, with a choice that can be disabled.
--}}
@use('App\Support\Admin\ProfileFieldWords')
@php
    $sentBack = $faults->form === $form;
    $chosen = $sentBack ? old('visibility', '') : ($visibility ?? '');
    $ticked = $sentBack ? old('inWebsiteDirectory') === '1' : $inDirectory;
    $visibilityFault = $faults->fieldFor($form, 'visibility');
    $directoryFault = $faults->fieldFor($form, 'inWebsiteDirectory');
    $valueCount = (int) ($valueCount ?? 0);
    $widths = array_flip(array_reverse(array_keys(ProfileFieldWords::VISIBLE_TO)));
    $ownWidth = $widths[$visibility ?? ''] ?? null;
    $wider = static fn (string $class): bool => $valueCount > 0 && $ownWidth !== null && ($widths[$class] ?? 0) > $ownWidth;
    $chosenValue = is_string($chosen) ? $chosen : '';
    $anyWider = array_filter(array_keys(ProfileFieldWords::VISIBLE_TO), $wider) !== [];
@endphp
<div class="mb-3" data-testid="profileFieldVisibility">
    <div class="form-label required" aria-hidden="true">Visible to</div>
    <fieldset class="mh-choices mh-choices--stacked" @if ($anyWider) aria-describedby="{{ $form }}-visibilityWider" @endif>
        <legend class="visually-hidden">Visible to</legend>
        <div class="mh-choices__set">
            @foreach (ProfileFieldWords::VISIBLE_TO as $choiceValue => $choiceLabel)
                <label class="mh-choices__choice" for="{{ $form }}-visibility-{{ $loop->index }}">
                    <input type="radio" id="{{ $form }}-visibility-{{ $loop->index }}" name="visibility" value="{{ $choiceValue }}" @checked($choiceValue === $chosenValue) @disabled($wider($choiceValue))>
                    <span>{{ $choiceLabel }}</span>
                </label>
            @endforeach
        </div>
    </fieldset>
    @if ($anyWider)
        <div class="form-hint" id="{{ $form }}-visibilityWider" data-testid="profileFieldWider">{{ ProfileFieldWords::widerRefused($valueCount) }}</div>
    @endif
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
