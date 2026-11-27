{{--
    The settings section of a plugin's page (App\Http\Controllers\Admin\Plugins\ShowPlugin), drawn where
    the API answers it. Beside the main column, about this plugin: its status, what it is used for, what
    it can do in words, the access to give its key, the address to give the outside system, and its id at
    the foot. In the main column its settings and keys, read-only, each by its label made from its key and
    its value in words (App\Support\Admin\IntegrationWords::settingValue()): a key (a secret setting) is never
    shown, and reads Set or Not set. Edit, in the card's head, opens the one form that changes them
    (admin.plugins.settingsEdit): in the modal where no setting is a key, its save redrawing the page's
    state (ShowPlugin::STATE), and as a page of its own where one is, since a form that holds a password
    field is never sent by the script that sends a modal's form (docs/codingStandards.md, Pages). Edit is
    drawn disabled, with the kit's sentence, for a person who may not change them. Then its recent problems.
--}}
@php
    use App\ApiClient\PluginSetting;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\Words;
    $abilities = array_values(array_filter(array_map(static fn (string $ability): ?string => IntegrationWords::ability($plugin->capability, $ability), $settings->abilities)));
    // A setting the site decides, such as a plugin's dev mode, is not an admin's to set, so it is not offered.
    $changeable = array_values(array_filter($settings->settings, static fn (PluginSetting $setting): bool => $setting->changeable));
    $devModeWords = IntegrationWords::devModeWords($settings, $plugin->capability);
    $holdsSecret = array_any($changeable, static fn (PluginSetting $setting): bool => $setting->secret);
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
        @if ($changeable !== [])
            <x-slot:actions>
                @if ($holdsSecret)
                    <x-button small :href="route('admin.plugins.settings.edit', ['pluginId' => $plugin->id])" operation="changePluginSettings" testid="editSettings">Edit</x-button>
                @else
                    <x-button small :href="route('admin.plugins.settings.edit', ['pluginId' => $plugin->id])" modal :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE" operation="changePluginSettings" testid="editSettings">Edit</x-button>
                @endif
            </x-slot:actions>
        @endif
        @if ($devModeWords !== null)
            <p data-testid="pluginDevMode"><strong>Dev mode:</strong> {{ $devModeWords }}</p>
        @endif
        @if ($changeable === [])
            <p class="mb-0">This plugin has no settings.</p>
        @else
            <dl class="mb-0" data-testid="settingsRead">
                @foreach ($changeable as $setting)
                    <dt data-testid="pluginSetting" data-key="{{ $setting->key }}">{{ Words::of($setting->key) }}</dt>
                    <dd @class(['mb-0' => $loop->last]) data-testid="pluginSettingValue">{{ IntegrationWords::settingValue($setting) }}</dd>
                @endforeach
            </dl>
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
