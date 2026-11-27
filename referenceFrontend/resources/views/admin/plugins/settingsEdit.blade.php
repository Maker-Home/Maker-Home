{{--
    The one form that changes a plugin's settings and keys (App\Http\Controllers\Admin\Plugins\ShowPlugin::edit(),
    docs/design.md R575): its fields (admin.plugins.sections.settingsFields), the plugin's version tag as the
    page read it (App\Support\Admin\RecordTags), and Save, which may ask the person to confirm it is them.
    Where no setting is a key ($holdsSecret false) it is a form's own page (<x-modal-page>), which Edit on
    the plugin's page opens in a modal, its save redrawing the page's state. Where one is, the form holds a
    password field, which the script that sends a modal's form never sends, so it is a page of its own with
    its head, and Edit leads to it (docs/codingStandards.md, Pages); Cancel leads back. A refusal draws the
    form again here, with its fields beside theirs, a key's field always empty.
--}}
@php
    $title = 'Edit the settings of '.$plugin->name;
    $back = route('admin.plugins.show', ['pluginId' => $plugin->id]);
    $action = route('admin.plugins.settings', ['pluginId' => $plugin->id]);
    $etag = \App\Support\Admin\RecordTags::forForm(request(), null, $plugin->etag);
@endphp
<x-layouts.admin :title="$title" width="reading">
    @if ($holdsSecret)
        <x-page-header :title="$title" :back="$back" :back-label="$plugin->name" />
        <x-card title="Settings and keys" id="settingsTitle">
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
            <form method="post" action="{{ $action }}" data-testid="settingsForm" data-mh-page novalidate>
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @include('admin.plugins.sections.settingsFields')
                <p class="text-secondary">You will be asked to confirm it is you.</p>
                <div class="d-flex gap-2">
                    <a class="align-self-center me-2" href="{{ $back }}">Cancel</a>
                    <x-button variant="primary" testid="saveSettings">Save</x-button>
                </div>
            </form>
        </x-card>
    @else
        <x-modal-page :title="$title" id="pluginSettings" testid="settingsForm" save="Save" method="patch" :back="$back" :action="$action" :refusal="$refusal" :etag="$etag">
            <x-slot:line>You will be asked to confirm it is you.</x-slot:line>
            @include('admin.plugins.sections.settingsFields')
        </x-modal-page>
    @endif
</x-layouts.admin>
