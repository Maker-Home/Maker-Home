{{--
    One plugin's page (App\Http\Controllers\Admin\Plugins\ShowPlugin): the sections the API answers, in
    their order, and nothing else (docs/design.md R575). A person shown no settings sees no status, no
    action and no setting.

    Where the settings are shown, its actions lead, in the page's header, each drawn disabled, with the
    kit's sentence, where the person may not make its call. Its state is
    On or Off, with one plain control: Enable where it is off, and Disable behind an "are you sure" where
    it is on, refused in place in the server's words. Test it now where it can run. Its one status word
    stands under the title: the status, or, where the plugin is not used here, No dev mode available for one held back only because this is a development site and Not used for any
    other reason, with the server's reason in a notice above everything else. Each acts in place: a change
    of state redraws the head, the notice and what it is (ShowPlugin::STATE), and Test it now the head and
    the recent problems (ShowPlugin::TEST). What a press did, and its refusal whatever form it names, is the page's
    notice (<x-notices>).

    Then each section: the problems with its settings the plugin reports, first, each a notice
    (admin.plugins.sections.problems), its settings, keys and recent problems (admin.plugins.sections.settings), its facts
    as a short list (admin.plugins.sections.facts), and an import source's runs
    (admin.plugins.sections.importRuns).
--}}
@php
    use App\ApiClient\PluginSectionType;
    use App\ApiClient\PluginState;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-notices.from every-refusal />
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
                        <x-permitted-action operation="disablePlugin" label="Disable" testid="switchOffForm">
                            <x-confirm-action id="switchOff" testid="switchOffForm" label="Disable" :title="'Disable '.$plugin->name.'?'" confirm="Disable" :action="route('admin.plugins.disable', ['pluginId' => $plugin->id])" :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $plugin->etag)">
                                <p>{{ IntegrationWords::pluginStateMeaning(PluginState::Off) }}</p>
                                <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                    @if ($settings->state !== PluginState::InUse)
                        <x-permitted-action operation="enablePlugin" label="Enable" testid="switchOnForm">
                            <form method="post" action="{{ route('admin.plugins.enable', ['pluginId' => $plugin->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE }}" data-testid="switchOnForm">
                                @csrf
                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $plugin->etag)" />
                                <button type="submit" class="btn btn-primary">Enable</button>
                            </form>
                        </x-permitted-action>
                    @endif
                    @if ($settings->fits)
                        <x-permitted-action operation="testPlugin" label="Test it now" testid="testForm">
                            <form method="post" action="{{ route('admin.plugins.test', ['pluginId' => $plugin->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::TEST }}" data-testid="testForm">
                                @csrf
                                <input type="hidden" name="idempotencyKey" value="{{ $testKey }}">
                                <button type="submit" class="btn btn-outline-secondary">Test it now</button>
                            </form>
                        </x-permitted-action>
                    @endif
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>


    <div id="pluginUnfit" data-mh-part>
        @if ($settings !== null && ! $settings->fits)
            <div class="alert alert-warning" role="status" data-testid="unfitReason">This plugin is not being used here. {{ $settings->unfitReason ?? 'The server gives no reason.' }}</div>
        @endif
    </div>

    @foreach ($types as $type)
        @if ($type === PluginSectionType::Problems && $problems !== [])
            @include('admin.plugins.sections.problems')
        @elseif ($type === PluginSectionType::Settings && $settings !== null)
            @include('admin.plugins.sections.settings')
        @elseif ($type === PluginSectionType::Facts && $facts !== [])
            @include('admin.plugins.sections.facts')
        @elseif ($type === PluginSectionType::ImportRuns && $importRuns !== null)
            @include('admin.plugins.sections.importRuns')
        @endif
    @endforeach
</x-layouts.admin>
