{{--
    One plugin (App\Http\Controllers\Admin\Plugins\ShowPlugin). Its actions lead, in the page's header, for
    a person who may manage plugins: Switch on where it is not on, Switch off behind an "are you sure"
    where it is, Test it now where it can run, and Switch on or off, which offers every status with what it
    means (saving the status it already has is how an update waiting is approved, as the API's reason
    says). Its one status word stands under the title: the status, or, where the plugin is not used here,
    No dev mode available for one held back only because this is a development site and Not used for any
    other reason, with the server's reason in a notice above everything else.

    Beside the main column, about this plugin: what it is used for, what it can do in words, the access to
    give its key, the address to give the outside system, and its id at the foot. In the main column its
    settings and keys, each drawn by the type the API gives with its description, its label made from its
    key, and carrying the value it was drawn with, so only what the person changes is sent (a yes or no as
    three plain choices: not set, yes, no); and its recent problems. A key (a secret setting) is never drawn
    back: the API sends none, its field is always empty and kept out of the browser's password store, and
    it is removed only by its tick. The settings form holds keys, so it is never opened in a modal.
--}}
@php
    use App\ApiClient\PluginSettingType;
    use App\ApiClient\PluginState;
    use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\Words;
    $stateRoute = route('admin.plugins.state', ['pluginId' => $plugin->id]);
    $abilities = array_values(array_filter(array_map(static fn (string $ability): ?string => IntegrationWords::ability($plugin->capability, $ability), $plugin->abilities)));
@endphp
<x-layouts.admin :title="$plugin->name">
    <x-page-header :title="$plugin->name" :back="route('admin.plugins')" back-label="Plugins">
        @if ($plugin->fits)
            <span class="badge {{ IntegrationWords::pluginStateBadge($plugin->state) }}" data-testid="pluginState">{{ IntegrationWords::pluginState($plugin->state) }}</span>
        @else
            <span class="badge bg-danger-lt" data-testid="pluginUnfit">{{ IntegrationWords::notUsed($plugin, true) }}</span>
        @endif
        <x-slot:actions>
            @if ($mayManage)
                @if ($plugin->state === PluginState::InUse)
                    <x-confirm-action id="switchOff" testid="switchOffForm" label="Switch off" :title="'Switch '.$plugin->name.' off?'" confirm="Switch it off" :action="$stateRoute" method="put">
                        <x-slot:fields><input type="hidden" name="state" value="{{ PluginState::Off->value }}"></x-slot:fields>
                        <p>{{ IntegrationWords::pluginStateMeaning(PluginState::Off) }}</p>
                        <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                    </x-confirm-action>
                @else
                    <form method="post" action="{{ $stateRoute }}" data-testid="switchOnForm">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="state" value="{{ PluginState::InUse->value }}">
                        <button type="submit" class="btn btn-primary">Switch on</button>
                    </form>
                @endif
                @if ($plugin->fits)
                    <form method="post" action="{{ route('admin.plugins.test', ['pluginId' => $plugin->id]) }}" data-testid="testForm">
                        @csrf
                        <input type="hidden" name="idempotencyKey" value="{{ $testKey }}">
                        <button type="submit" class="btn btn-outline-secondary">Test it now</button>
                    </form>
                @endif
                <x-confirm-action id="changeState" testid="stateForm" tone="primary" label="Switch on or off" :title="'Switch '.$plugin->name.' on or off'" confirm="Save" :action="$stateRoute" method="put">
                    <fieldset>
                        <legend class="form-label">Set it to</legend>
                        @foreach (PluginState::cases() as $case)
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="state" value="{{ $case->value }}" @checked($plugin->state === $case)>
                                <span class="form-check-label">{{ IntegrationWords::pluginState($case) }}: {{ IntegrationWords::pluginStateMeaning($case) }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                    <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                </x-confirm-action>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    @if (! $plugin->fits)
        <div class="alert alert-warning" role="status" data-testid="unfitReason">This plugin is not being used here. {{ $plugin->unfitReason ?? 'The server gives no reason.' }}</div>
    @endif

    <x-split>
        <x-slot:side>
            <x-card title="About this plugin" id="manifestTitle">
                <dl class="mb-0" data-testid="manifest">
                    <dt>Status</dt>
                    <dd>{{ IntegrationWords::pluginState($plugin->state) }}@if (! $plugin->fits), but not used here @endif</dd>
                    <dt>Used for</dt>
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
                    <dt>Access to give it</dt>
                    <dd data-testid="leastAuthority">{{ $plugin->leastAuthority ?? 'None stated' }}</dd>
                    <dt>Address to give the outside system</dt>
                    <dd class="text-break">{{ $plugin->incomingWebhookAddress ?? 'None. A plugin has one only if it takes incoming webhooks, and only while it is not off and can run.' }}</dd>
                    <dt>Plugin id</dt>
                    <dd class="mb-0"><code data-testid="pluginId">{{ $plugin->id }}</code></dd>
                </dl>
            </x-card>
        </x-slot:side>

        <x-card title="Settings and keys" id="settingsTitle">
            @if ($plugin->settings === [])
                <p class="mb-0">This plugin has no settings.</p>
            @elseif ($mayChangeSettings)
                <form method="post" action="{{ route('admin.plugins.settings', ['pluginId' => $plugin->id]) }}" data-testid="settingsForm" novalidate>
                    @csrf
                    @method('PUT')
                    @foreach ($plugin->settings as $setting)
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
                    <button type="submit" class="btn btn-primary">Save the settings</button>
                </form>
            @else
                <dl class="mb-0" data-testid="settingsList">
                    @foreach ($plugin->settings as $setting)
                        <dt>{{ Words::of($setting->key) }}</dt>
                        <dd @class(['mb-0' => $loop->last])>{{ $setting->secret ? ($setting->isSet ? 'saved, hidden' : 'not set') : ($setting->isSet ? ChangePluginSettings::shown($setting->value) : 'not set') }}<div class="text-secondary">{{ $setting->description }}</div></dd>
                    @endforeach
                </dl>
            @endif
        </x-card>

        <x-card title="Recent problems" id="faultsTitle" class="mt-3" flush>
            @if ($faultsRefusal !== null)
                <div class="card-body"><x-refusal :refusal="$faultsRefusal" /></div>
            @elseif ($faults === [])
                <div class="card-body"><x-empty testid="noFaults">No problems recorded.</x-empty></div>
            @else
                <x-table label="The problems" :headings="['When', 'What went wrong', 'What it was doing', 'Technical detail', 'Log reference']" data-testid="faults">
                    @foreach ($faults as $fault)
                        <tr>
                            <td><x-moment :at="$fault->at" /></td>
                            <td>{{ IntegrationWords::faultKind($fault->kind) }}</td>
                            <td>{{ IntegrationWords::action($fault->action) }}</td>
                            <td><details><summary>Show</summary><span class="text-break">{{ $fault->summary }}</span></details></td>
                            <td data-minor><code>{{ $fault->requestId ?? 'None' }}</code></td>
                        </tr>
                    @endforeach
                </x-table>
                <x-admin.pager :first="$firstFaults" :next="$nextFaults" label="Pages of the problems" footer />
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
