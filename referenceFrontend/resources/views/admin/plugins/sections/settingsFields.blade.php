{{--
    A plugin's settings and keys as the form of its page holds them (admin.plugins.show), each drawn by the
    type the API gives with its description, its label made from its key, and carrying the value it was
    drawn with, so only what the person changes is sent (a yes or no as three plain choices: not set, yes,
    no). A key (a secret setting) is never drawn back: the API sends none, its field is always empty and
    kept out of the browser's password store, and it is removed only by its tick. $changeable is the
    settings the form offers, and $refusal the form's own refusal, whose fields are drawn beside theirs.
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
            $fault = $refusal !== null && $refusal->concerns($fieldName) ? $refusal->fields[$fieldName] : null;
            $type = ChangePluginSettings::fieldType($setting);
            $label = Words::of($setting->key);
        @endphp
        <div data-testid="pluginSetting" data-key="{{ $setting->key }}">
            @if ($setting->secret)
                <x-field :field="$fieldName" :id="$fieldId" :label="$label" type="password" width="long" value="" autocomplete="new-password" :error="$fault"
                         :hint="$setting->description.' '.($setting->isSet ? 'Saved. It is never shown again. Type a new one to replace it, or leave this empty to keep it.' : 'Not set yet. Once saved, it is never shown again.')" />
                @if ($setting->isSet)
                    <div class="mb-3">
                        <x-field :field="'clear.'.$setting->key" :id="$fieldId.'-clear'" label="Remove the saved value" type="checkbox" />
                    </div>
                @endif
            @elseif ($type === PluginSettingType::Boolean)
                @php($chosen = old($fieldName, ChangePluginSettings::shown($setting->value)))
                <input type="hidden" name="drawn[{{ $setting->key }}]" value="{{ ChangePluginSettings::shown($setting->value) }}">
                <x-choices class="mb-3" :name="'settings['.$setting->key.']'" :id="$fieldId" :label="$label" :choices="['' => 'Not set', '1' => 'Yes', '0' => 'No']" :value="is_string($chosen) ? $chosen : ''" :hint="$setting->description" :error="$fault" />
            @else
                <input type="hidden" name="drawn[{{ $setting->key }}]" value="{{ ChangePluginSettings::shown($setting->value) }}">
                <x-field :field="$fieldName" :id="$fieldId" :label="$label" :type="match ($type) { PluginSettingType::Integer, PluginSettingType::Number => 'number', PluginSettingType::Address => 'url', default => 'text' }" :width="match ($type) { PluginSettingType::Integer, PluginSettingType::Number => 'short', PluginSettingType::Address => 'long', default => 'full' }"
                         :step="match ($type) { PluginSettingType::Integer => '1', PluginSettingType::Number => 'any', default => null }"
                         :value="old($fieldName, ChangePluginSettings::shown($setting->value))" autocomplete="off" spellcheck="false" :error="$fault"
                         :hint="$setting->description.($setting->isSet ? '' : ' Not set yet.')" />
            @endif
        </div>
    @endforeach
