{{--
    One tab of the Session settings page (App\Http\Controllers\Admin\Sessions\SessionSettings\ShowSessionSettings,
    ADM-21, EVT-7, EVT-31, EVT-47): $tab the tab shown (App\Support\Admin\Sessions\SessionSettingCards::DEFAULTS
    or EVERY_EVENT), $cardSettings every setting of its cards as readSetting answered it, by key, and $maySet
    whether the person may change settings (setSetting).

    The page header, Session settings, stands above the strip of the two tabs, Defaults and Every class and
    session (<x-tabs>), each a page of its own address, switched in place. The panel under the strip
    (<x-tab-panel>) starts with the tab's line, then holds one form, which carries each setting's tag as this
    read gave it: a refusal of its Save above the cards,
    after a later setting was refused where an earlier one saved the line that says so, then each subject of
    the tab as a heading with its cards under it, in the order SessionSettingCards::CARDS declares them, and one
    Save at the foot (App\Http\Controllers\Admin\Sessions\SessionSettings\SaveSessionSettings), which redraws the
    panel in place. A card that names a view is drawn by it (admin.events.sessionSettings.terms, .reviews);
    every other by admin.events.sessionSettings.card. Without the permission to change settings the Save is
    drawn disabled with the words of the settings' pages.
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
        <form method="post" action="{{ $tab === SessionSettingCards::DEFAULTS ? route('admin.sessionSettings.save') : route('admin.sessionSettings.everyEvent.save') }}" data-mh-target="tabPanel">
            @csrf
            @foreach ($cardSettings as $key => $setting)
                <x-record-tag :etag="RecordTags::forForm(request(), $form, $setting->etag, $key)" :of="$key" />
            @endforeach
            @foreach (SessionSettingCards::subjects($tab) as $subject => $cards)
                <section class="mb-4" aria-labelledby="{{ $form }}-{{ \Illuminate\Support\Str::camel($subject) }}" data-testid="sessionSettingsSubject">
                    <h2 class="mh-record-section__title" id="{{ $form }}-{{ \Illuminate\Support\Str::camel($subject) }}">{{ $subject }}</h2>
                    @foreach ($cards as $card)
                        @include(SessionSettingCards::CARDS[$card]['view'] ?? 'admin.sessions.sessionSettings.card', ['card' => $card])
                    @endforeach
                </section>
            @endforeach
            <x-permitted-action operation="setSetting" label="Save" testid="saveSessionSettings" :words="ShowSessionSettings::NO_PERMISSION">
                <x-button variant="primary" testid="saveSessionSettings">Save</x-button>
            </x-permitted-action>
        </form>
    </x-tab-panel>
</x-layouts.admin>
