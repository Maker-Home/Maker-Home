{{--
    A plugin's settings and keys as the form of its page holds them (admin.plugins.show), each drawn by the
    type the API gives with its description, its label made from its key, and carrying the value it was
    drawn with, so only what the person changes is sent (a yes or no as three plain choices: not set, yes,
    no). A key (a secret setting) is never drawn back: the API sends none, its field is always empty and
    kept out of the browser's password store, and it is removed only by its tick. $changeable is the
    settings the form offers, and $refusal the form's own refusal, whose fields are drawn beside theirs.

    A setting picked from the plugin's own list (INT-17) is the kit's combobox holding a value: it searches
    the list as a person types (admin.plugins.choices, App\Http\Controllers\Admin\Plugins\SearchPluginChoices)
    from the first letter, shows the list's first rows as it takes the focus, writes the pick's id and its
    name, and Clear empties it; it is drawn disabled with the kit's words for a person who may not read the
    plugin's lists, which hold its company's customers and vendors; with script off its Search sends the form there by POST. A map of picks is a
    table under the setting's own words, one row for each entry of the core's list (its name), one column
    for each field the manifest declares: a pick, or a switch whose label is the field's words. The ids drawn
    are kept beside each (drawnPicks, drawnMaps), so only what the person changes is sent
    (App\Http\Controllers\Admin\Plugins\ChangePluginSettings::picks()).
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
            @elseif ($type === PluginSettingType::Choice)
                @php
                    $fault ??= $refusal !== null && $refusal->concerns('picks.'.$setting->key) ? $refusal->fields['picks.'.$setting->key] : null;
                @endphp
                <input type="hidden" name="drawnPicks[{{ $setting->key }}]" value="{{ $setting->choice->id ?? '' }}">
                <div class="mb-3">
                    <x-combobox :source="route('admin.plugins.choices', ['pluginId' => $plugin->id, 'list' => $setting->list ?? ''])" :value="'picks['.$setting->key.']'" :name="'pickNames['.$setting->key.']'"
                                :chosen="$setting->choice === null ? null : ['id' => $setting->choice->id, 'name' => $setting->choice->name]" :label="$label" method="post" before="rows" :fewest="1" width="long" operation="listPluginSettingChoices"
                                :hint="$setting->description.($setting->isSet ? '' : ' Not set yet.')" :id="$fieldId" :testid="'pick-'.$setting->key" />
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
