{{--
    One tab of the Session settings page: the header above the strip of the two tabs, Defaults and Every program
    and session, and under it one form of the tab's cards with one Save at the foot (ADM-21, EVT-7, EVT-31,
    EVT-47). $tab is the tab shown, $cardSettings every setting of its cards as read, by key, and $maySet
    whether the person may change settings, Save drawn disabled with the words of the settings' pages where not.
    Each tab is a page of its own address, switched in place; the form carries each setting's tag as this read
    gave it, a refusal of its Save stands above the cards, with the line that an earlier setting saved where a
    later one was refused, and Save redraws the panel in place. A card that names a view is drawn by it; every
    other by the shared card.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionSettings\ShowSessionSettings')
@use('App\Support\Admin\Sessions\SessionSettingCards')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\SeveralCallSave')
@php
    $form = SessionSettingCards::form($tab);
    $othersSaved = $faults->form === $form ? SeveralCallSave::othersSaved(app(\App\Services\Admin\AdminFeedback::class)) : null;
@endphp
<x-layouts.admin :title="ShowSessionSettings::TITLE">
    <x-page-header :title="ShowSessionSettings::TITLE" />
    <x-tabs label="Session settings pages" :tabs="array_combine(array_values(SessionSettingCards::ROUTES), array_values(ShowSessionSettings::TABS))" class="mb-3" data-testid="sessionSettingsTabs" />
    <x-tab-panel data-testid="{{ $form }}">
        <p class="text-secondary mb-3" data-testid="sessionSettingsLine">{{ ShowSessionSettings::LINES[$tab] }}</p>
        @if ($othersSaved !== null)
            <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
        @endif
        @if ($faults->refusalFor($form) !== null)
            <x-refusal :refusal="$faults->refusalFor($form)" />
        @endif
        <form method="post" action="{{ $tab === SessionSettingCards::DEFAULTS ? route('admin.sessionSettings.save') : route('admin.sessionSettings.everySession.save') }}" data-mh-target="tabPanel">
            @csrf
            @foreach ($cardSettings as $key => $setting)
                <x-record-tag :etag="RecordTags::forForm(request(), $form, $setting->etag, $key)" :of="$key" />
            @endforeach
            @foreach (SessionSettingCards::of($tab) as $card)
                @include(SessionSettingCards::CARDS[$card]['view'] ?? 'admin.sessions.sessionSettings.card', ['card' => $card])
            @endforeach
            <x-permitted-action operation="setSetting" label="Save" testid="saveSessionSettings" :words="ShowSessionSettings::NO_PERMISSION">
                <x-button variant="primary" testid="saveSessionSettings">Save</x-button>
            </x-permitted-action>
        </form>
    </x-tab-panel>
</x-layouts.admin>
