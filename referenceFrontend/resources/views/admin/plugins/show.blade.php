{{--
    One plugin's page, which is its form (App\Http\Controllers\Admin\Plugins\ShowPlugin, docs/design.md R575).
    Under its head (<x-record-head>, the part #pluginHead), which stays in view: the way back and stepping
    ($steps), the plugin's own name, and in its line its one status word: the status, or, where the plugin is
    not used here, No dev mode for one held back only because this is a development site and Not used for
    any other reason, with the server's reason in a notice under the head (#pluginUnfit); for a person shown
    no settings, its type in words. Save, which sends the form, with Discard, drawn disabled with $saveWhyOff
    where the person may not change the settings, and More. More holds Test the connection, where it can run,
    with the idempotency key the page drew ($testKey), redrawing the head and the recent problems
    (ShowPlugin::TEST), and the plugin's one plain switch: Enable where it is not on, at the first press, and
    Disable where it is on, behind an "are you sure", each with the plugin's version tag as it was read and
    refused in place in the server's words, redrawing the head, the notice, what it is and the form
    (ShowPlugin::STATE), the page asking first where the form holds changes not saved. Each is drawn
    disabled, with the kit's sentence, where the person may not make its call. A person shown no settings
    is drawn no act, no Save and no setting.

    Then the problems with its settings the plugin reports, each a notice in the plugin's own words
    (admin.plugins.sections.problems). Then the sections: about this plugin first (#pluginManifest,
    admin.plugins.sections.manifest), then, for a plugin that connects by OAuth ($connects), its Connection
    (#pluginConnection, admin.plugins.sections.connection), outside the form, then the form's, then, for an
    accounting plugin ($accounting), its Postings (#pluginPostings): how many tasks of the list Accounting postings the person
    is given ($postingsToMend, the line left out where they work no such list) and Open the posting log, drawn
    disabled where the person may not list the postings; then its Clearing balances
    (admin.money.accounting.balances), then the others in the order the read gives them ($types, App\Support\Admin\PluginPage::types()), and the head's links in that same order,
    a type this frontend does not know passed over. Settings and keys, in the part #pluginSettings: the
    form (#pluginSettingsForm, PATCH to the page's own address), with the version tag, its refusal, the place
    the page was opened from as a hidden field, the dev-mode line and the fields
    (admin.plugins.sections.settingsFields), inside a fieldset disabled with the kit's words where the person
    may not change them; a plugin with no setting an admin may change has no form, and says so. A form that
    holds a key's field is sent as a page (public/assets/parts.js), any other in place. After the form, at
    the settings' place, its recent problems (#faultsList, admin.plugins.sections.faults) a page at a time; at their own places, its
    facts (admin.plugins.sections.facts), a message transport's channels a post may go to
    (admin.plugins.sections.destinations), and an import source's runs (admin.plugins.sections.importRuns). What a
    press did, and a refusal of an act of the head (Test the connection, Enable, Disable), is the page's
    notice (<x-notices>); a refused dry run is drawn in its form.
--}}
@php
    use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
    use App\Http\Controllers\Admin\Plugins\ShowPlugin;
    use App\ApiClient\PluginSectionType;
    use App\ApiClient\PluginState;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\Lists\ListUrl;
    use App\Support\Admin\TaskListWords;
    use App\Support\Admin\RecordTags;
    use App\Support\Kit\NoPermission;
    $hasForm = $settings !== null && $changeable !== [];
    $saveRefusal = $formFaults->refusalFor(ChangePluginSettings::FORM);
    // About this plugin is the first section and the settings, the record's form, the next; the others follow in the read's order.
    $hasManifest = $settings !== null && in_array(PluginSectionType::Settings, $types, true);
    $sections = ($hasManifest ? ['pluginManifest' => 'About this plugin'] : []) + ($connects ? ['pluginConnectionSection' => 'Connection'] : []) + ($settings !== null ? ['pluginSettingsSection' => 'Settings and keys'] : []) + ($accounting ? ['pluginPostings' => 'Postings', 'pluginBalances' => 'Clearing balances'] : []);
    foreach ($types as $type) {
        $sections += match (true) {
            $type === PluginSectionType::Settings && $settings !== null => ['faultsList' => 'Recent problems'],
            $type === PluginSectionType::Details && $facts !== [] => ['pluginDetails' => 'At a glance'],
            $type === PluginSectionType::Destinations && $destinations !== null => ['pluginDestinations' => 'Channels'],
            $type === PluginSectionType::ImportRuns && $importRuns !== null => ['pluginImportRuns' => 'Import runs'],
            default => [],
        };
    }
    $tone = $settings === null ? \App\Enums\Tone::Neutral : ($settings->fits ? IntegrationWords::pluginStateTone($settings->state) : \App\Enums\Tone::Danger);
@endphp
<x-layouts.admin :title="$plugin->name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$plugin->name" :steps="$steps" part="pluginHead" :form="$hasForm ? ShowPlugin::FORM_ID : null" :save-why-off="$saveWhyOff"
                   :discard="route('admin.plugins.show', ['pluginId' => $plugin->id, ...$kept])" :redraw="\App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE" :changed="$formFaults->form === ChangePluginSettings::FORM"
                   :sections="count($sections) > 1 ? $sections : []" :tone="$tone">
        <x-slot:line>
            @if ($settings !== null)
                @if ($settings->fits)
                    <x-status :tone="IntegrationWords::pluginStateTone($settings->state)" data-testid="pluginState">{{ IntegrationWords::pluginState($settings->state) }}</x-status>
                    @if (IntegrationWords::siteUse($settings) !== null)
                        <x-status tone="info" data-testid="pluginSiteUse">{{ IntegrationWords::siteUse($settings) }}</x-status>
                    @endif
                @else
                    <x-status tone="danger" data-testid="pluginUnfit">{{ IntegrationWords::notUsed($settings, true) }}</x-status>
                @endif
            @else
                <span class="text-secondary" data-testid="pluginType">{{ IntegrationWords::capability($plugin->capability) }}</span>
            @endif
        </x-slot:line>
        @if ($settings !== null)
            <x-slot:actions>
                @if ($settings->fits)
                    <x-permitted-action item operation="testPlugin" label="Test the connection" testid="testForm">
                        <form method="post" action="{{ route('admin.plugins.test', ['pluginId' => $plugin->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::TEST }}" data-testid="testForm">
                            @csrf
                            <input type="hidden" name="idempotencyKey" value="{{ $testKey }}">
                            @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
                            <x-dropdown.item testid="testForm" title="It uses the settings as saved, and reaches the outside system.">Test the connection</x-dropdown.item>
                        </form>
                    </x-permitted-action>
                @endif
                @if ($settings->state === PluginState::InUse)
                    <x-permitted-action item operation="disablePlugin" label="Disable" testid="switchOffForm">
                        <x-confirm-action item id="switchOff" testid="switchOffForm" label="Disable" :title="'Disable '.$plugin->name.'?'" confirm="Disable"
                                          :action="route('admin.plugins.disable', ['pluginId' => $plugin->id, ...$kept])" :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE"
                                          :etag="RecordTags::forForm(request(), null, $plugin->etag)">
                            <x-slot:fields>@isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset</x-slot:fields>
                            <p>{{ IntegrationWords::pluginStateMeaning(PluginState::Off) }}</p>
                            <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @else
                    <x-permitted-action item operation="enablePlugin" label="Enable" testid="switchOnForm">
                        <form method="post" action="{{ route('admin.plugins.enable', ['pluginId' => $plugin->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE }}" data-testid="switchOnForm">
                            @csrf
                            <x-record-tag :etag="RecordTags::forForm(request(), null, $plugin->etag)" />
                            @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
                            <x-dropdown.item testid="switchOnForm">Enable</x-dropdown.item>
                        </form>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        @endif
    </x-record-head>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Plugins\TestPlugin::FORM, 'asNotice' => true, 'faults' => $formFaults])
    <div class="mh-record">
        <div id="pluginUnfit" data-mh-part>
            @if ($settings !== null && ! $settings->fits)
                <x-alert tone="warning" data-testid="unfitReason">This plugin is not being used here. {{ $settings->unfitReason ?? 'The server gives no reason.' }}</x-alert>
            @endif
        </div>
        @if ($problems !== [])
            @include('admin.plugins.sections.problems')
        @endif

        @if ($hasManifest)
            @include('admin.plugins.sections.manifest')
        @endif
        @if ($connects)
            @include('admin.plugins.sections.connection')
        @endif
        @if ($settings !== null)
            @php($devModeWords = IntegrationWords::devModeWords($settings, $plugin->capability))
            <div id="pluginSettings" data-mh-part>
                @if ($hasForm)
                    <form id="{{ ShowPlugin::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.plugins.change', ['pluginId' => $plugin->id, ...$kept]) }}"
                          data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::STATE }}" data-testid="settingsForm" novalidate>
                        @csrf
                        @method('PATCH')
                        <x-record-tag :etag="$etag" />
                        @isset($kept[ListUrl::FIELD])
                            <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
                        @endisset
                        @if ($saveRefusal !== null)
                            <div class="mh-record__refusal" data-testid="settingsRefused"><x-refusal :refusal="$saveRefusal" /></div>
                        @endif
                        <x-record-section id="pluginSettingsSection" title="Settings and keys" card testid="sectionSettings">
                            @if ($devModeWords !== null)
                                <p data-testid="pluginDevMode"><strong>Dev mode:</strong> {{ $devModeWords }}</p>
                            @endif
                            <fieldset @disabled(! $fieldsOpen) data-testid="settingsFields">
                                @if (! $fieldsOpen)
                                    <div class="form-hint mb-3" data-testid="settingsNoPermission">{{ NoPermission::WORDS }}</div>
                                @endif
                                @include('admin.plugins.sections.settingsFields', ['refusal' => $saveRefusal])
                            </fieldset>
                            <p class="form-hint mb-0" data-testid="settingsReauthentication">You will be asked to confirm it is you.</p>
                        </x-record-section>
                    </form>
                @else
                    <x-record-section id="pluginSettingsSection" title="Settings and keys" card testid="sectionSettings">
                        @if ($devModeWords !== null)
                            <p data-testid="pluginDevMode"><strong>Dev mode:</strong> {{ $devModeWords }}</p>
                        @endif
                        <p class="mb-0" data-testid="noSettings">This plugin has no settings.</p>
                    </x-record-section>
                @endif
            </div>
        @endif
        @if ($accounting)
            <x-record-section id="pluginPostings" title="Postings" testid="sectionPostings">
                <x-card title="Postings" id="pluginPostingsTitle" testid="postingsToMendCard">
                    @if ($postingsToMend !== null)
                        <p data-testid="postingsToMend">{{ $postingsToMend === 0 ? 'No '.lcfirst(TaskListWords::title('accountingPostings', 0)) : $postingsToMend.' '.lcfirst(TaskListWords::title('accountingPostings', $postingsToMend)) }}.</p>
                    @endif
                    <x-button :href="route('admin.accountingPostings.index')" operation="listAccountingPostings" testid="openPostingLog">Open the posting log</x-button>
                </x-card>
            </x-record-section>
            <x-record-section id="pluginBalances" title="Clearing balances" testid="sectionBalances">
                @include('admin.money.accounting.balances', ['cardId' => 'pluginBalancesTitle', 'booksName' => $plugin->name])
            </x-record-section>
        @endif
        @foreach ($types as $type)
            @if ($type === PluginSectionType::Settings && $settings !== null)
                @include('admin.plugins.sections.faults')
            @elseif ($type === PluginSectionType::Details && $facts !== [])
                @include('admin.plugins.sections.facts')
            @elseif ($type === PluginSectionType::Destinations && $destinations !== null)
                @include('admin.plugins.sections.destinations')
            @elseif ($type === PluginSectionType::ImportRuns && $importRuns !== null)
                @include('admin.plugins.sections.importRuns')
            @endif
        @endforeach
    </div>
</x-layouts.admin>
