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
    $valueCount = (int) ($valueCount ?? 0);
    $widths = array_flip(array_reverse(array_keys(ProfileFieldWords::VISIBLE_TO)));
    $ownWidth = $widths[$visibility ?? ''] ?? null;
    $wider = static fn (string $class): bool => $valueCount > 0 && $ownWidth !== null && ($widths[$class] ?? 0) > $ownWidth;
    $widerClasses = array_values(array_filter(array_keys(ProfileFieldWords::VISIBLE_TO), $wider));
@endphp
<x-choices class="mb-3" data-testid="profileFieldVisibility" name="visibility" :id="$form.'-visibility'" label="Visible to" required stacked :hide-label="false"
           :choices="ProfileFieldWords::VISIBLE_TO" :value="is_string($chosen) ? $chosen : ''" :disabled-choices="$widerClasses"
           :hint="$widerClasses === [] ? null : ProfileFieldWords::widerRefused($valueCount)" :form="$form" field="visibility" :faults="$faults" />
<fieldset class="mb-3" data-mh-enabled-when="visibility:name profile" data-testid="profileFieldDirectory">
    <legend class="visually-hidden">Website directory</legend>
    <x-field :form="$form" :faults="$faults" field="inWebsiteDirectory" :label="ProfileFieldWords::DIRECTORY_TICK" type="checkbox" :checked="$inDirectory" :aria-describedby="$form.'-directoryWhy'" />
    <div class="form-hint" id="{{ $form }}-directoryWhy" data-mh-disabled-words hidden>{{ ProfileFieldWords::DIRECTORY_ADMIN_ONLY }}</div>
</fieldset>
