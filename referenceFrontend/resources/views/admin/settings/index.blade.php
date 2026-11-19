{{--
    The system's settings (App\Http\Controllers\Admin\Settings\ListSettings), under the organization's
    name, time zone and currency. Each setting is read by its name in words, with its line under it where
    it has one (App\Support\Admin\SettingWords), and its value with its unit, and the name opens the
    setting's own page, where its key is kept under Technical details. On a phone each row is a block.
--}}
<x-layouts.admin title="Settings">
    <x-page-header title="Settings">Open a setting to change it.</x-page-header>
    <x-admin-notices :done="$done" :refusal="$refusal" />
    <x-card title="The organization" id="organizationTitle" testid="organization">
        @if ($organization === null)
            <p class="mb-0 text-secondary">The organization's details could not be loaded. Try again in a minute.</p>
        @else
            <dl class="row mb-0">
                <dt class="col-sm-3">Name</dt>
                <dd class="col-sm-9">{{ $organization->name }}</dd>
                <dt class="col-sm-3">Time zone</dt>
                <dd class="col-sm-9">{{ $organization->timeZone }}</dd>
                <dt class="col-sm-3">Currency</dt>
                <dd class="col-sm-9 mb-0">{{ $organization->currency }}</dd>
            </dl>
        @endif
    </x-card>
    <x-card title="Every setting" id="settingsTitle" part="settingsList" testid="settings" flush class="mt-3">
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($settings === [])
            <x-empty testid="noSettings">No settings on this page.</x-empty>
        @else
            <x-table label="The settings" :headings="['Setting', 'Value', 'Last updated']">
                @foreach ($settings as $setting)
                    <tr data-testid="setting" data-key="{{ $setting->key }}">
                        <td>
                            <a href="{{ route('admin.settings.show', ['settingKey' => $setting->key]) }}">@include('admin.settings.name', ['settingKey' => $setting->key])</a>
                            @if (\App\Support\Admin\SettingWords::hint($setting->key) !== null)
                                <div class="small text-secondary" data-testid="settingHint">{{ \App\Support\Admin\SettingWords::hint($setting->key) }}</div>
                            @endif
                        </td>
                        <td>@include('admin.settings.value', ['setting' => $setting])</td>
                        <td data-minor><x-moment :at="$setting->updatedAt" /></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <x-admin.pager target="settingsList" :next="$next" :first="$first" />
        </div>
    </x-card>
</x-layouts.admin>
