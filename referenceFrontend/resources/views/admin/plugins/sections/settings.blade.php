{{--
    The settings section of a plugin's page (App\Http\Controllers\Admin\Plugins\ShowPlugin), drawn where
    the API answers it. Beside the main column, about this plugin: its status, what it is used for, what
    it can do in words, the access to give its key, the address to give the outside system, and its id at
    the foot. In the main column its settings and keys, each drawn by the type the API gives with its
    description, its label made from its key, and carrying the value it was drawn with, so only what the
    person changes is sent (a yes or no as three plain choices: not set, yes, no); and its recent
    problems. A key (a secret setting) is never drawn back: the API sends none, its field is always empty
    and kept out of the browser's password store, and it is removed only by its tick. The settings form
    holds keys, so it is never opened in a modal. For a person who may not change them
    ($mayChangeSettings) the form is drawn inside a disabled fieldset with its values, a key's field still
    empty, and Save the settings drawn disabled with the kit's sentence.
--}}
@php
    use App\ApiClient\PluginSetting;
    use App\ApiClient\PluginSettingType;
    use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\Words;
    $abilities = array_values(array_filter(array_map(static fn (string $ability): ?string => IntegrationWords::ability($plugin->capability, $ability), $settings->abilities)));
    // A setting the site decides, such as a plugin's dev mode, is not an admin's to set, so it is not offered.
    $changeable = array_values(array_filter($settings->settings, static fn (PluginSetting $setting): bool => $setting->changeable));
    $devModeWords = IntegrationWords::devModeWords($settings, $plugin->capability);
@endphp
<x-split>
    <x-slot:side>
        <x-card title="About this plugin" id="manifestTitle" part="pluginManifest">
            <dl class="mb-0" data-testid="manifest">
                <dt>Status</dt>
                <dd>{{ IntegrationWords::pluginState($settings->state) }}@if (! $settings->fits), but not used here @endif</dd>
                <dt>Type</dt>
                <dd>{{ IntegrationWords::capability($plugin->capability) }}</dd>
                <dt>What it can do</dt>
                <dd data-testid="abilities">
                    @if ($abilities === [])
                        Nothing extra
                    @else
                        <ul class="mb-0 ps-3">
                            @foreach ($abilities as $ability)
                                <li>{{ $ability }}</li>
                            @endforeach
                        </ul>
                    @endif
                </dd>
                <dt>Required permissions</dt>
                <dd data-testid="leastAuthority">{{ $settings->leastAuthority ?? 'None stated' }}</dd>
                <dt>Webhook URL</dt>
                <dd class="text-break">{{ $settings->incomingWebhookAddress ?? 'None. A plugin has one only if it takes incoming webhooks, and only while it is not off and can run.' }}</dd>
                <dt>Plugin id</dt>
                <dd class="mb-0"><code data-testid="pluginId">{{ $plugin->id }}</code></dd>
            </dl>
        </x-card>
    </x-slot:side>

    <x-card title="Settings and keys" id="settingsTitle" part="pluginSettings">
        @if ($devModeWords !== null)
            <p data-testid="pluginDevMode"><strong>Dev mode:</strong> {{ $devModeWords }}</p>
        @endif
        @if ($changeable === [])
            <p class="mb-0">This plugin has no settings.</p>
        @else
            <form method="post" action="{{ route('admin.plugins.settings', ['pluginId' => $plugin->id]) }}" data-testid="settingsForm" novalidate>
                @csrf
                @method('PATCH')
                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $plugin->etag)" />
                <fieldset {{ $mayChangeSettings ? '' : 'disabled' }}>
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
                    <p class="text-secondary">You will be asked to confirm it is you.</p>
                    <x-permitted-action operation="changePluginSettings" label="Save the settings" testid="saveSettings">
                        <button type="submit" class="btn btn-primary" data-testid="saveSettings">Save the settings</button>
                    </x-permitted-action>
                </fieldset>
            </form>
        @endif
    </x-card>

    <x-card title="Recent problems" id="faultsTitle" part="faultsList" class="mt-3" flush>
        @if ($faultsRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$faultsRefusal" /></div>
        @elseif ($faults === [])
            <div class="card-body"><x-empty testid="noFaults">No problems recorded.</x-empty></div>
        @else
            <x-table label="The problems" :headings="['When', 'Error', 'What it was doing', 'Technical detail', 'Request ID']" data-testid="faults">
                @foreach ($faults as $fault)
                    <tr>
                        <td><x-moment :at="$fault->at" /></td>
                        <td>{{ IntegrationWords::faultType($fault->type) }}</td>
                        <td>{{ IntegrationWords::action($fault->action) }}</td>
                        <td><details><summary>Show</summary><span class="text-break">{{ $fault->summary }}</span></details></td>
                        <td data-minor><code>{{ $fault->requestId ?? 'None' }}</code></td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager :list="$faultsPage" target="faultsList runsList" :first="$firstFaults" :previous="$previousFaults" :next="$nextFaults" label="Pages of the problems" footer />
        @endif
    </x-card>
</x-split>
