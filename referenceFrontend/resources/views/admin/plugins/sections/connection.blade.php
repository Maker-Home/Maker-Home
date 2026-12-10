{{--
    Connection, the section of a plugin that connects by OAuth (App\Http\Controllers\Admin\Plugins\ShowPlugin,
    INT-17, W-148), after About this plugin and before the form, a part of the page (#pluginConnection) that
    Disconnect and a change of the plugin's state redraw. It says whether the plugin holds its company's grant
    ($settings->connected) and the address to register at the company as the app's redirect address
    ($returnAddress). Not connected, Connect sends the admin to the company, by the step that links there,
    a page of its own (data-mh-page); connected, Disconnect asks first and acts in place
    (ShowPlugin::CONNECTION), with the plugin's version tag. Each is drawn disabled with the kit's words
    where the person may not make its call, and a refusal of either stands in the section.
--}}
@use('App\Http\Controllers\Admin\Plugins\ConnectPlugin')
@use('App\Http\Controllers\Admin\Plugins\DisconnectPlugin')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\RecordTags')
<div id="pluginConnection" data-mh-part>
    <x-record-section id="pluginConnectionSection" title="Connection" card testid="sectionConnection">
        @include('admin.shared.formRefusal', ['form' => ConnectPlugin::FORM, 'faults' => $formFaults])
        @include('admin.shared.formRefusal', ['form' => DisconnectPlugin::FORM, 'faults' => $formFaults])
        <p data-testid="connectionState">
            <x-status :tone="$settings->connected ? 'success' : 'warning'">{{ $settings->connected ? 'Connected' : 'Not connected' }}</x-status>
            {{ $settings->connected ? $plugin->name.' has granted access.' : 'Connect to grant access at '.$plugin->name.'. Save the client ID and secret first.' }}
        </p>
        <p class="form-hint" data-testid="returnAddress">Register this redirect URI in the app at {{ $plugin->name }}: <code class="text-break">{{ $returnAddress }}</code></p>
        @if ($settings->connected)
            <x-permitted-action operation="disconnectPlugin" label="Disconnect" testid="disconnectForm">
                <x-confirm-action id="disconnect" testid="disconnectForm" label="Disconnect" :title="'Disconnect '.$plugin->name.'?'" confirm="Disconnect"
                                  :action="route('admin.plugins.disconnect', ['pluginId' => $plugin->id, ...$kept])" :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::CONNECTION"
                                  :etag="RecordTags::forForm(request(), DisconnectPlugin::FORM, $plugin->etag)">
                    <x-slot:fields>@isset($kept[ListAddress::FIELD])<input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">@endisset</x-slot:fields>
                    <p>Its access at {{ $plugin->name }} is revoked, and nothing more is sent there until it is connected again.</p>
                    <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                </x-confirm-action>
            </x-permitted-action>
        @else
            <x-permitted-action operation="connectPlugin" label="Connect" testid="connectForm">
                <form method="post" action="{{ route('admin.plugins.connect', ['pluginId' => $plugin->id, ...$kept]) }}" data-mh-page data-testid="connectForm">
                    @csrf
                    @isset($kept[ListAddress::FIELD])<input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">@endisset
                    <x-button variant="primary" testid="connect">Connect</x-button>
                </form>
            </x-permitted-action>
            <p class="form-hint mt-2 mb-0">You will be asked to confirm it is you.</p>
        @endif
    </x-record-section>
</div>
