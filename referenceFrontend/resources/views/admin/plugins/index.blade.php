{{--
    The plugins (App\Http\Controllers\Admin\Plugins\ShowPlugins): each with what it is used for, its one
    status word (On or Off, or, where it is not used here, No dev mode for
    one held back on a development site and Not used for any other reason, the server's reason on hover;
    the plugin's page says it whole) and its problems in the last day, filtered by status
    with plain choices that are links, a page at a time. The choices and Show all redraw the choices,
    #pluginChips, and the list, #pluginsList, in place. The list holds the plugins the API shows the
    person something of; a plugin whose settings the person may not see has no status or problems drawn,
    and the choices of status are $states, every status for a person who may see them and none for
    anyone else, who is drawn no choices. A plugin whose files are missing is drawn from its record: its name,
    not a link since it has no page, a few words saying its files are missing, and Disable, which brings the
    person back here. Every other plugin's name leads to its page with the list's address ($from), so the page
    steps through the list as it was filtered. On a phone the table stacks.
--}}
@php
    use App\ApiClient\PluginState;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\PluginPage;
    $chips = [['label' => 'All', 'href' => route('admin.plugins'), 'current' => $state === null]];
    foreach ($states as $case) {
        $chips[] = ['label' => IntegrationWords::pluginState($case), 'href' => route('admin.plugins', ['state' => $case->value]), 'current' => $state === $case];
    }
    $filtered = $state !== null || $capability !== null;
@endphp
<x-layouts.admin title="Plugins">
    <x-page-header title="Plugins">Each plugin connects one outside system, such as a payment company, email or chat.</x-page-header>

    @if ($states !== [])
        <x-chips id="pluginChips" data-mh-part label="Show plugins by status" :chips="$chips" target="pluginChips pluginsList" class="mb-3" data-testid="pluginFilters" />
    @endif

    <section id="pluginsList" data-mh-part class="card" aria-labelledby="pluginsTitle">
        <div class="card-header"><h2 class="card-title" id="pluginsTitle">Installed plugins</h2></div>
        @if ($plugins === [])
            <div class="card-body">
                <x-empty testid="noPlugins">
                    {{ $filtered ? 'No results.' : 'No plugins are installed.' }}
                    @if ($filtered)
                        <x-slot:action><x-button :href="route('admin.plugins')" target="pluginChips pluginsList">Show all</x-button></x-slot:action>
                    @endif
                </x-empty>
            </div>
        @else
            <x-table label="The plugins" :headings="['Plugin', 'Type', 'Status', 'Problems in the last day']" data-testid="plugins">
                @foreach ($plugins as $plugin)
                    @php($settings = PluginPage::settings($plugin))
                    <tr data-testid="plugin">
                        @if ($plugin->filesMissing)
                            <td><span class="text-secondary" aria-disabled="true" title="Its files are missing, so it has no page.">{{ $plugin->name }}</span></td>
                            <td><span class="text-secondary">—</span></td>
                            <td colspan="2" data-testid="pluginFilesMissing">
                                <x-status tone="danger">Files missing</x-status>
                                <span class="text-secondary">Its files are missing, so it is not used. Disable it, or put its files back.</span>
                                <x-permitted-action operation="disablePlugin" label="Disable" testid="switchOffForm">
                                    <x-confirm-action :id="'switchOff'.$plugin->id" testid="switchOffForm" label="Disable" :title="'Disable '.$plugin->name.'?'" confirm="Disable" :action="route('admin.plugins.disable', ['pluginId' => $plugin->id])" target="pluginChips pluginsList"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $plugin->etag)">
                                        <x-slot:fields><input type="hidden" name="from" value="list"></x-slot:fields>
                                        <p>{{ IntegrationWords::pluginStateMeaning(PluginState::Off) }}</p>
                                        <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            </td>
                            @continue
                        @endif
                        <td><a href="{{ route('admin.plugins.show', ['pluginId' => $plugin->id, ...$from]) }}">{{ $plugin->name }}</a></td>
                        <td>{{ IntegrationWords::capability($plugin->capability) }}</td>
                        <td>
                            @if ($settings === null)
                                <span class="text-secondary">—</span>
                            @elseif ($settings->fits)
                                <x-status :tone="IntegrationWords::pluginStateTone($settings->state)">{{ IntegrationWords::pluginState($settings->state) }}</x-status>
                                @if (IntegrationWords::siteUse($settings) !== null)
                                    <x-status tone="info" data-testid="pluginSiteUse">{{ IntegrationWords::siteUse($settings) }}</x-status>
                                @endif
                            @else
                                <x-status tone="danger" data-testid="pluginUnfit" title="{{ $settings->unfitReason }}">{{ IntegrationWords::notUsed($settings) }}</x-status>
                            @endif
                        </td>
                        <td>
                            @if ($settings === null)
                                <span class="text-secondary">—</span>
                            @elseif ($settings->recentFaultCount > 0)
                                <span class="badge bg-danger-lt">{{ $settings->recentFaultCount }}</span>
                            @else
                                None
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$listPage" target="pluginsList" :first="$firstPage" :previous="$previousPage" :next="$nextPage" label="Pages of the plugins" footer />
    </section>
</x-layouts.admin>
