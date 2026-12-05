{{--
    The input of a person's value of one of the organization's fields (docs/design.md MEM-13), by the
    field's type, as the profile's form, the Details section of the admin's page of a person and onboarding's step all draw it,
    labelled with the field's name. $form is the form's name on its page, $field the field as the form's
    refusal names it, $name the input's name, $definition the field (listProfileFields) and $value the value
    on record, typed as the API answered it, or null. Optional: $noPermission (drawn disabled with the
    value and not sent, the kit's one sentence as its hint: docs/codingStandards.md, Pages); $sized (a number,
    a date and a yes or no drawn short, as wide as what goes in them, on the admin's Details of a person;
    every other at the form's width).

    Text is a text input of at most 1000 characters (PersonInput::PROFILE_FIELD_MAX_LENGTH); Number a number input; Date a date input; each
    emptied to clear it. Yes or no is a select of No answer, Yes and No; Single choice a select of No
    answer and the choices; Multiple choice a tick for each choice, none ticked to clear it. A choice the
    person holds that the field no longer offers is drawn chosen, or ticked, and says so. The value is sent
    as {$name}[value] ({$name}[value][] for the ticks) beside a hidden {$name}[type] holding the field's
    type, which App\Support\Admin\ProfileFieldInput::fromForm() reads. After a refusal of this form what
    was sent is drawn again, marked where the refusal names it.
--}}
@use('App\ApiClient\ProfileFieldType')
@use('App\Support\Admin\ProfileFieldInput')
@use('App\Support\Admin\ProfileFieldWords')
@php
    $fieldType = ProfileFieldInput::typeOf($definition->type);
    $inputId = $form.'-'.str_replace(['.', '[', ']'], '-', $field);
    $fault = $faults->fieldFor($form, $field);
    $noPermission = (bool) ($noPermission ?? false);
    $hintText = $noPermission ? \App\Support\Kit\NoPermission::WORDS : null;
    $describedBy = trim(($hintText !== null ? $inputId.'-hint ' : '').($fault !== null ? $inputId.'-error' : ''));
    $held = ProfileFieldInput::forForm($fieldType, $value ?? null);
    $oldName = preg_replace('/\[([^\]]*)\]/', '.$1', $name);
    $sentBack = $faults->form === $form && old($oldName.'.'.ProfileFieldInput::TYPE) !== null;
    $entered = $sentBack ? old($oldName.'.'.ProfileFieldInput::VALUE) : $held;
    $offered = $definition->choices ?? [];
    $kept = in_array($fieldType, ProfileFieldInput::WITH_CHOICES, true)
        ? array_values(array_unique(array_diff([...ProfileFieldInput::listOf(is_array($held) ? $held : [$held]), ...ProfileFieldInput::listOf(is_array($entered) ? $entered : [$entered])], $offered)))
        : [];
    $valueName = $name.'['.ProfileFieldInput::VALUE.']';
@endphp
<input type="hidden" name="{{ $name }}[{{ ProfileFieldInput::TYPE }}]" value="{{ $fieldType->value }}" @disabled($noPermission)>
@if ($fieldType === ProfileFieldType::MultipleChoice)
    @php
        $ticked = is_array($entered) ? ProfileFieldInput::listOf($entered) : [];
    @endphp
    <fieldset class="mb-3" id="{{ $inputId }}" data-testid="profileFieldInput" @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
        <legend class="form-label">{{ $definition->name }}</legend>
        @foreach ([...$offered, ...$kept] as $choice)
            <label class="form-check">
                <input @class(['form-check-input', 'is-invalid' => $fault !== null]) type="checkbox" name="{{ $valueName }}[]" value="{{ $choice }}" @checked(in_array($choice, $ticked, true)) @disabled($noPermission)>
                <span class="form-check-label">{{ $choice }}{{ in_array($choice, $kept, true) ? ProfileFieldWords::NO_LONGER_OFFERED : '' }}</span>
            </label>
        @endforeach
        @if ($hintText !== null)
            <div class="form-hint" id="{{ $inputId }}-hint">{{ $hintText }}</div>
        @endif
        @if ($fault !== null)
            <div class="invalid-feedback d-block" id="{{ $inputId }}-error">{{ $fault }}</div>
        @endif
    </fieldset>
@else
    @php
        $chosen = is_string($entered) ? $entered : '';
        $choiceField = $fieldType === ProfileFieldType::Boolean || $fieldType === ProfileFieldType::Choice;
        $options = match (true) {
            $fieldType === ProfileFieldType::Boolean => ['' => ProfileFieldWords::NO_ANSWER, ProfileFieldInput::YES => ProfileFieldWords::YES, ProfileFieldInput::NO => ProfileFieldWords::NO],
            $choiceField => ['' => ProfileFieldWords::NO_ANSWER, ...array_combine($offered, $offered), ...array_combine($kept, array_map(static fn (string $choice): string => $choice.ProfileFieldWords::NO_LONGER_OFFERED, $kept))],
            default => null,
        };
    @endphp
    <div data-testid="profileFieldInput">
        <x-field :field="$field" :name="$valueName" :id="$inputId" :label="$definition->name" :value="$chosen" :width="($sized ?? false) && in_array($fieldType, [ProfileFieldType::Number, ProfileFieldType::Date, ProfileFieldType::Boolean], true) ? 'short' : 'full'" :error="$fault" :no-permission="$noPermission" :options="$options"
                 :type="$choiceField ? 'select' : match ($fieldType) { ProfileFieldType::Number => 'number', ProfileFieldType::Date => 'date', default => 'text' }"
                 :autocomplete="$choiceField ? null : 'off'" :step="$fieldType === ProfileFieldType::Number ? 'any' : null"
                 :maxlength="$fieldType === ProfileFieldType::Text ? \App\Http\Controllers\Admin\People\PersonInput::PROFILE_FIELD_MAX_LENGTH : null" />
    </div>
@endif
