{{--
    The fields of a form a plugin describes (INT-6), each drawn by the type the API gives, as a setting is:
    text, an address, a whole number, a number, a yes or no as a checkbox, a choice as a list of the field's
    own choices, and a secret as a password field that is never drawn back. Each carries its description
    and its fault from $refusal, the form's own refusal, under it. What was typed is drawn again after a
    refusal, a secret never.
--}}
@php
    use App\ApiClient\PluginSettingType;
@endphp
@foreach ($fields as $field)
    @php
        $name = ($field->type === PluginSettingType::Choice ? 'picks.' : 'values.').$field->key;
        $fault = $refusal !== null && $refusal->concerns($name) ? $refusal->fields[$name] : null;
        $fieldId = 'pluginField-'.$field->key;
        $drawn = old('values.'.$field->key, $field->value === null ? '' : (is_bool($field->value) ? ($field->value ? '1' : '') : (string) $field->value));
    @endphp
    @if ($field->secret)
        <x-field :field="$name" :id="$fieldId" :label="$field->label" type="password" width="long" value="" autocomplete="new-password" :required="$field->needed" :hint="$field->description" :error="$fault" />
    @elseif ($field->type === PluginSettingType::Choice)
        <x-field :field="$name" :id="$fieldId" :label="$field->label" type="select" width="long" :options="['' => 'None', ...array_column(array_map(static fn ($choice): array => ['id' => $choice->id, 'name' => $choice->name], $field->choices), 'name', 'id')]" :value="old('picks.'.$field->key, $field->choice->id ?? '')" :required="$field->needed" :hint="$field->description" :error="$fault" />
    @elseif ($field->type === PluginSettingType::Boolean)
        <x-field :field="$name" :id="$fieldId" :label="$field->label" type="checkbox" value="1" :checked="$drawn === '1'" :hint="$field->description" :error="$fault" />
    @elseif ($field->type === PluginSettingType::Integer || $field->type === PluginSettingType::Number)
        <x-field :field="$name" :id="$fieldId" :label="$field->label" type="number" width="short" :value="$drawn" :required="$field->needed" :hint="$field->description" :error="$fault" />
    @elseif ($field->type === PluginSettingType::Url)
        <x-field :field="$name" :id="$fieldId" :label="$field->label" type="url" width="long" :value="$drawn" :required="$field->needed" :hint="$field->description" :error="$fault" />
    @else
        <x-field :field="$name" :id="$fieldId" :label="$field->label" width="long" :value="$drawn" :required="$field->needed" :hint="$field->description" :error="$fault" />
    @endif
@endforeach
