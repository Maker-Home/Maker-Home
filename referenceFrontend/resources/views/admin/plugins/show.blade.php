{{--
    One plugin's page (App\Http\Controllers\Admin\Plugins\ShowPlugin): the sections the API answers, in
    their order, and nothing else (docs/design.md R575). A person shown no settings sees no status, no
    action and no setting.

    Where the settings are shown, its actions lead, in the page's header, each drawn disabled, with the
    kit's sentence, where $mayManage says the person lacks the permission to manage plugins. Its state is one plain control: Switch on where it is not in use, Switch off behind an "are
    you sure" where it is, and Switch on again where it is in use and not used here, since giving it its
    state again is how an update waiting is approved, as the API's reason says. Test it now where it can
    run. Wind it down, for a plugin not off, offers the two states between on and off with what each
    means. Its one status word stands under the title: the status, or, where the plugin is not used here,
    No dev mode available for one held back only because this is a development site and Not used for any
    other reason, with the server's reason in a notice above everything else. Each acts in place: a change
    of state redraws the head, the notice and what it is (ShowPlugin::STATE), and Test it now the head and
    the recent problems (ShowPlugin::TEST).

    Then each section: its settings, keys and recent problems (admin.plugins.sections.settings), its facts
    as a short list (admin.plugins.sections.facts), and an import source's runs
    (admin.plugins.sections.importRuns).
--}}
@php
    use App\ApiClient\PluginSectionType;
    use App\ApiClient\PluginState;
    use App\Support\Admin\IntegrationWords;
    $stateRoute = route('admin.plugins.state', ['pluginId' => $plugin->id]);
@endphp
<x-layouts.admin :title="$plugin->name">
    <div id="pluginHead" data-mh-part>
        <x-page-header :title="$plugin->name" :back="route('admin.plugins')" back-label="Plugins">
            @if ($settings !== null)
                @if ($settings->fits)
                    <span class="badge {{ IntegrationWords::pluginStateBadge($settings->state) }}" data-testid="pluginState">{{ IntegrationWords::pluginState($settings->state) }}</span>
                    @if (IntegrationWords::siteUse($settings) !== null)
                        <span class="badge bg-info-lt" data-testid="pluginSiteUse">{{ IntegrationWords::siteUse($settings) }}</span>
                    @endif
                @else
                    <span class="badge bg-danger-lt" data-testid="pluginUnfit">{{ IntegrationWords::notUsed($settings, true) }}</span>
                @endif
            @else
                <span class="text-secondary">{{ IntegrationWords::capability($plugin->capability) }}</span>
            @endif
            <x-slot:actions>
                @if ($settings !== null)
                    @if ($settings->state === PluginState::InUse)
                        <x-permitted-action :when="$mayManage" label="Disable" testid="switchOffForm">
                            <x-confirm-action id="switchOff" testid="switchOffForm" label="Disable" :title="'Disable '.$plugin->name.'?'" confirm="Disable" :action="$stateRoute" method="put" :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE">
                                <x-slot:fields><input type="hidden" name="state" value="{{ PluginState::Off->value }}"></x-slot:fields>
                                <p>{{ IntegrationWords::pluginStateMeaning(PluginState::Off) }}</p>
                                <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                    @if ($settings->state !== PluginState::InUse || ! $settings->fits)
                        <x-permitted-action :when="$mayManage" :label="$settings->state === PluginState::InUse ? 'Approve update' : 'Enable'" testid="switchOnForm">
                            <form method="post" action="{{ $stateRoute }}" data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE }}" data-testid="switchOnForm">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="state" value="{{ PluginState::InUse->value }}">
                                <button type="submit" class="btn btn-primary">{{ $settings->state === PluginState::InUse ? 'Approve update' : 'Enable' }}</button>
                            </form>
                        </x-permitted-action>
                    @endif
                    @if ($settings->fits)
                        <x-permitted-action :when="$mayManage" label="Test it now" testid="testForm">
                            <form method="post" action="{{ route('admin.plugins.test', ['pluginId' => $plugin->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::TEST }}" data-testid="testForm">
                                @csrf
                                <input type="hidden" name="idempotencyKey" value="{{ $testKey }}">
                                <button type="submit" class="btn btn-outline-secondary">Test it now</button>
                            </form>
                        </x-permitted-action>
                    @endif
                    @if ($settings->state !== PluginState::Off)
                        <x-permitted-action :when="$mayManage" label="Wind it down" testid="windDownForm">
                            <x-confirm-action id="windDown" testid="windDownForm" tone="secondary" label="Wind it down" :title="'Wind '.$plugin->name.' down'" confirm="Save" :action="$stateRoute" method="put" :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE">
                                <fieldset>
                                    <legend class="form-label">Set it to</legend>
                                    @foreach ([PluginState::Closing, PluginState::HistoryOnly] as $case)
                                        <label class="form-check">
                                            <input class="form-check-input" type="radio" name="state" value="{{ $case->value }}" @checked($settings->state === $case || ($settings->state === PluginState::InUse && $loop->first))>
                                            <span class="form-check-label">{{ IntegrationWords::pluginState($case) }}: {{ IntegrationWords::pluginStateMeaning($case) }}</span>
                                        </label>
                                    @endforeach
                                </fieldset>
                                <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div id="pluginUnfit" data-mh-part>
        @if ($settings !== null && ! $settings->fits)
            <div class="alert alert-warning" role="status" data-testid="unfitReason">This plugin is not being used here. {{ $settings->unfitReason ?? 'The server gives no reason.' }}</div>
        @endif
    </div>

    @foreach ($types as $type)
        @if ($type === PluginSectionType::Settings && $settings !== null)
            @include('admin.plugins.sections.settings')
        @elseif ($type === PluginSectionType::Facts && $facts !== [])
            @include('admin.plugins.sections.facts')
        @elseif ($type === PluginSectionType::ImportRuns && $importRuns !== null)
            @include('admin.plugins.sections.importRuns')
        @endif
    @endforeach
</x-layouts.admin>
