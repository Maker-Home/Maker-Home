{{--
    A plugin's settings and keys as its one form holds them (admin.plugins.settingsEdit), each drawn by the
    type the API gives with its description, its label made from its key, and carrying the value it was
    drawn with, so only what the person changes is sent (a yes or no as three plain choices: not set, yes,
    no). A key (a secret setting) is never drawn back: the API sends none, its field is always empty and
    kept out of the browser's password store, and it is removed only by its tick. $changeable is the
    settings the form offers, and $refusal the form's refusal, whose fields are drawn beside theirs.
--}}
@php
    use App\ApiClient\PluginSettingType;
    use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
    use App\Support\Admin\Words;
@endphp
    @foreach ($changeable as $setting)
        @php
            $fieldId = 'setting'.$loop->index;
            $fieldName = 'settings.'.$setting->key;
            $atFault = $refusal !== null && $refusal->concerns($fieldName);
            $type = ChangePluginSettings::fieldType($setting);
            $describedBy = $fieldId.'Hint'.($atFault ? ' '.$fieldId.'Error' : '');
            $label = Words::of($setting->key);
        @endphp
        <div class="mb-3" data-testid="pluginSetting" data-key="{{ $setting->key }}">
            @if ($setting->secret)
                <label class="form-label" for="{{ $fieldId }}">{{ $label }}</label>
                <input type="password" @class(['form-control', 'is-invalid' => $atFault]) id="{{ $fieldId }}" name="settings[{{ $setting->key }}]" value="" autocomplete="new-password" aria-describedby="{{ $describedBy }}" @if ($atFault) aria-invalid="true" @endif>
                <div class="form-hint" id="{{ $fieldId }}Hint">{{ $setting->description }} {{ $setting->isSet ? 'Saved. It is never shown again. Type a new one to replace it, or leave this empty to keep it.' : 'Not set yet. Once saved, it is never shown again.' }}</div>
                @if ($setting->isSet)
                    <label class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" name="clear[{{ $setting->key }}]" value="1">
                        <span class="form-check-label">Remove the saved value</span>
                    </label>
                @endif
            @elseif ($type === PluginSettingType::Boolean)
                @php($chosen = old($fieldName, ChangePluginSettings::shown($setting->value)))
                <input type="hidden" name="drawn[{{ $setting->key }}]" value="{{ ChangePluginSettings::shown($setting->value) }}">
                <x-choices :name="'settings['.$setting->key.']'" :id="$fieldId" :label="$label" :choices="['' => 'Not set', '1' => 'Yes', '0' => 'No']" :value="is_string($chosen) ? $chosen : ''" aria-describedby="{{ $describedBy }}" />
                <div class="form-hint" id="{{ $fieldId }}Hint">{{ $setting->description }}</div>
            @else
                <input type="hidden" name="drawn[{{ $setting->key }}]" value="{{ ChangePluginSettings::shown($setting->value) }}">
                <label class="form-label" for="{{ $fieldId }}">{{ $label }}</label>
                <input type="{{ match ($type) { PluginSettingType::Integer, PluginSettingType::Number => 'number', PluginSettingType::Address => 'url', default => 'text' } }}" @if ($type === PluginSettingType::Integer) step="1" @elseif ($type === PluginSettingType::Number) step="any" @endif @class(['form-control', 'is-invalid' => $atFault]) id="{{ $fieldId }}" name="settings[{{ $setting->key }}]" value="{{ old($fieldName, ChangePluginSettings::shown($setting->value)) }}" autocomplete="off" spellcheck="false" aria-describedby="{{ $describedBy }}" @if ($atFault) aria-invalid="true" @endif>
                <div class="form-hint" id="{{ $fieldId }}Hint">{{ $setting->description }} {{ $setting->isSet ? '' : 'Not set yet.' }}</div>
            @endif
            @if ($atFault)
                <div class="invalid-feedback d-block" id="{{ $fieldId }}Error">{{ $refusal->fields[$fieldName] }}</div>
            @endif
        </div>
    @endforeach
