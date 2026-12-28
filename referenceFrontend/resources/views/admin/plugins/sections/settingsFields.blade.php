{{--
    A plugin's settings and keys as the form of its page holds them, each drawn by the type the API gives, with
    its description and a label made from its key (INT-17). $changeable are the settings the form offers, and
    $refusal the form's own refusal, whose fields are drawn beside theirs. Each field carries the value it was
    drawn with, so only what the person changes is sent, a yes or no as three plain choices: not set, yes, no. A
    key, a secret setting, is never drawn back: its field is always empty, behind a masked placeholder where one
    is saved, and kept out of the browser's password store, and it is removed only by its tick. A default the
    manifest declares is drawn as the field's placeholder, and as the words of a yes or no's empty choice. A setting picked from the plugin's own list is the kit's combobox
    holding a value, which searches the list as a person types, writes the pick's id and its name, and empties
    on Clear; it is drawn disabled with the kit's words for a person who may not read the plugin's lists, and
    with script off its Search sends the form there by POST. A map of picks is a table, one row for each entry
    of the core's list and one column for each field the manifest declares, a pick or a switch, the ids drawn
    kept beside each.
--}}
@php
    use App\ApiClient\PluginSettingType;
    use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
    use App\Support\Admin\Words;
    use App\Support\Kit\SavedSecret;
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
                         :placeholder="SavedSecret::placeholder($setting->hasValue)" :hint="$setting->description.' '.SavedSecret::hint($setting->hasValue)" />
                @if ($setting->hasValue)
                    <div class="mb-3">
                        <x-field :field="'clear.'.$setting->key" :id="$fieldId.'-clear'" label="Remove the saved value" type="checkbox" />
                    </div>
                @endif
            @elseif ($type === PluginSettingType::Choice)
                @php
                    $fault ??= $refusal !== null && $refusal->concerns('picks.'.$setting->key) ? $refusal->fields['picks.'.$setting->key] : null;
                @endphp
                <input type="hidden" name="drawnPicks[{{ $setting->key }}]" value="{{ $setting->choice->id ?? '' }}">
                <div class="mb-3">
                    <x-combobox :source="route('admin.plugins.choices', ['pluginId' => $plugin->id, 'list' => $setting->list ?? ''])" :value="'picks['.$setting->key.']'" :name="'pickNames['.$setting->key.']'"
                                :chosen="$setting->choice === null ? null : ['id' => $setting->choice->id, 'name' => $setting->choice->name]" :label="$label" method="post" before="rows" :fewest="1" width="long" operation="listPluginSettingChoices"
                                :hint="$setting->description.($setting->hasValue ? '' : ' Not set yet.')" :id="$fieldId" :testid="'pick-'.$setting->key" />
                    @if ($fault !== null)
                        <div class="invalid-feedback d-block" role="alert">{{ $fault }}</div>
                    @endif
                </div>
            @elseif ($type === PluginSettingType::ChoiceMap)
                @php
                    $fault ??= $refusal !== null && $refusal->concerns('picks.'.$setting->key) ? $refusal->fields['picks.'.$setting->key] : null;
                @endphp
                <fieldset class="mb-3" data-testid="pickMap" aria-describedby="{{ $fieldId }}-hint">
                    <legend class="form-label">{{ $label }}</legend>
                    <div class="form-hint mb-2" id="{{ $fieldId }}-hint">{{ $setting->description }}</div>
                    @if ($fault !== null)
                        <div class="invalid-feedback d-block mb-2" role="alert">{{ $fault }}</div>
                    @endif
                    <input type="hidden" name="drawnMaps[{{ $setting->key }}]" value="{{ ChangePluginSettings::mapKey(ChangePluginSettings::drawnMap($setting)) }}">
                    @if ($setting->entries === [])
                        <p class="text-secondary mb-0" data-testid="pickMapEmpty">Nothing to map yet.</p>
                    @else
                        <x-table :label="$label" :headings="['Name', ...array_map(static fn (\App\ApiClient\PluginSettingField $field): string => Words::of($field->key), $setting->fields)]" wide :card="false">
                            @foreach ($setting->entries as $entry)
                                <tr data-testid="pickMapRow" data-entry="{{ $entry->key }}">
                                    <th scope="row">{{ $entry->name }}</th>
                                    @foreach ($setting->fields as $field)
                                        @php
                                            $cellId = $fieldId.'-'.$loop->parent->index.'-'.$loop->index;
                                            $cellName = 'maps['.$setting->key.']['.$entry->key.']['.$field->key.']';
                                            $pick = ChangePluginSettings::pickOf($setting, $entry->key, $field->key);
                                        @endphp
                                        <td>
                                            @if ($field->type === PluginSettingType::Boolean)
                                                <input type="hidden" name="{{ $cellName }}" value="0">
                                                <x-field :field="'maps.'.$setting->key.'.'.$entry->key.'.'.$field->key" :name="$cellName" :id="$cellId" :label="$field->description" type="switch" value="1" :checked="$pick?->on === true" testid="pickSwitch" />
                                            @else
                                                <x-combobox :source="route('admin.plugins.choices', ['pluginId' => $plugin->id, 'list' => $field->list ?? ''])" :value="$cellName" :name="'mapNames['.$setting->key.']['.$entry->key.']['.$field->key.']'"
                                                            :chosen="$pick?->choice === null ? null : ['id' => $pick->choice->id, 'name' => $pick->choice->name]" :label="Words::of($field->key).' for '.$entry->name" hide-label method="post" before="rows" :fewest="1" operation="listPluginSettingChoices"
                                                            :id="$cellId" testid="pickCell" />
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </fieldset>
            @elseif ($type === PluginSettingType::Boolean)
                @php($chosen = old($fieldName, ChangePluginSettings::shown($setting->value)))
                <input type="hidden" name="drawn[{{ $setting->key }}]" value="{{ ChangePluginSettings::shown($setting->value) }}">
                <x-choices class="mb-3" :name="'settings['.$setting->key.']'" :id="$fieldId" :label="$label" :choices="['' => match ($setting->default) { true => 'Default (Yes)', false => 'Default (No)', default => 'Not set' }, '1' => 'Yes', '0' => 'No']" :value="is_string($chosen) ? $chosen : ''" :hint="$setting->description" :error="$fault" />
            @else
                <input type="hidden" name="drawn[{{ $setting->key }}]" value="{{ ChangePluginSettings::shown($setting->value) }}">
                <x-field :field="$fieldName" :id="$fieldId" :label="$label" :type="match ($type) { PluginSettingType::Integer, PluginSettingType::Number => 'number', PluginSettingType::Url => 'url', default => 'text' }" :width="match ($type) { PluginSettingType::Integer, PluginSettingType::Number => 'short', PluginSettingType::Url => 'long', default => 'full' }"
                         :step="match ($type) { PluginSettingType::Integer => '1', PluginSettingType::Number => 'any', default => null }"
                         :value="old($fieldName, ChangePluginSettings::shown($setting->value))" autocomplete="off" spellcheck="false" :error="$fault"
                         :placeholder="$setting->default === null ? null : ChangePluginSettings::shown($setting->default)" :hint="$setting->description.($setting->hasValue || $setting->default !== null ? '' : ' Not set yet.')" />
            @endif
        </div>
    @endforeach
