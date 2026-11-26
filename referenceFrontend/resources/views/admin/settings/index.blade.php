{{--
    The system's settings (App\Http\Controllers\Admin\Settings\ListSettings), under the organization's
    name, time zone and currency. Each setting is read by its name in words, with its line under it where
    it has one (App\Support\Admin\SettingWords), and its value with its unit, and the name opens the
    setting's own page, where its key is kept under Technical details. On a phone each row is a block.

    The card The organization ends with its logo, drawn small from its public address, or a line that
    the header shows the name, and the form that uploads one (App\Http\Controllers\Admin\Settings\SetOrganizationLogo):
    a plain file field, never the kit's picture field, so the file is sent as chosen and a clear
    background stays clear, with its limits under it, and Remove behind its "are you sure" where there is
    one. Upload and Remove act in place: they redraw the card and the header's brand (siteBrand), with a
    refusal of the file in the API's words inside the card. Each is drawn disabled, with the kit's
    sentence, where the person may not make its call, and the field inside a fieldset disabled without
    $mayUploadLogo.
--}}
@use('App\Http\Controllers\Admin\Settings\SetOrganizationLogo')
@php
    $notArrived = app(\App\Support\Kit\FileUploads::class)->notArrived();
    $logoRefusal = $faults->refusalFor(SetOrganizationLogo::FORM);
@endphp
<x-layouts.admin title="Settings">
    <x-page-header title="Settings">Open a setting to change it.</x-page-header>
    <x-admin-notices :done="$done" :refusal="$refusal" />
    <x-card title="The organization" id="organizationTitle" part="organizationCard" testid="organization">
        @if ($organization === null)
            <p class="mb-0 text-secondary">The organization's details could not be loaded. Try again in a minute.</p>
        @else
            <dl class="row mb-0">
                <dt class="col-sm-3">Name</dt>
                <dd class="col-sm-9">{{ $organization->name }}</dd>
                <dt class="col-sm-3">Time zone</dt>
                <dd class="col-sm-9">{{ $organization->timeZone }}</dd>
                <dt class="col-sm-3">Currency</dt>
                <dd class="col-sm-9">{{ $organization->currency }}</dd>
                <dt class="col-sm-3">Logo</dt>
                <dd class="col-sm-9 mb-0" data-testid="logo">
                    @if ($organization->logo !== null)
                        <img class="mh-organization-logo" src="{{ route('organization.logo', ['organizationLogoId' => $organization->logo->id]) }}" width="{{ $organization->logo->width }}" height="{{ $organization->logo->height }}" alt="{{ $organization->name }}">
                    @else
                        <span class="text-secondary">None. The header shows the name.</span>
                    @endif
                </dd>
            </dl>
            @if ($logoRefusal !== null)
                <div class="mt-3"><x-refusal :refusal="$logoRefusal" /></div>
            @endif
            <form method="post" action="{{ route('admin.organization.logo.set') }}" enctype="multipart/form-data" data-mh-file-not-arrived="{{ $notArrived }}" class="mt-3" data-testid="setLogo" data-mh-target="organizationCard siteBrand">
                @csrf
                <fieldset {{ $mayUploadLogo ? '' : 'disabled' }}>
                    <label class="form-label" for="organization-logo">Logo</label>
                    <div class="d-flex flex-wrap gap-2">
                        <input type="file" @class(['form-control', 'w-auto', 'is-invalid' => $logoRefusal !== null]) id="organization-logo" name="{{ SetOrganizationLogo::FILE_FIELD }}"
                               accept="image/png,image/jpeg,image/webp" aria-describedby="organization-logo-hint" required data-testid="logoFile">
                        <x-permitted-action operation="setOrganizationLogo" label="Upload" testid="uploadLogo">
                            <button type="submit" class="btn btn-primary" data-testid="uploadLogo">Upload</button>
                        </x-permitted-action>
                    </div>
                    <div class="form-hint" id="organization-logo-hint">PNG, JPEG or WebP, up to 1 MB. Shown in every page's header and on the sign-in pages.</div>
                </fieldset>
            </form>
            @if ($organization->logo !== null)
                <div class="mt-3">
                    <x-permitted-action operation="removeOrganizationLogo" label="Remove" testid="removeLogo">
                        <x-confirm-action id="removeLogo" testid="removeLogo" label="Remove" title="Remove the logo?" confirm="Remove" method="delete"
                                          :action="route('admin.organization.logo.remove')" :level="3" target="organizationCard siteBrand">
                            <p class="mb-0">Every page's header and the sign-in pages show the name again.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                </div>
            @endif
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
            <x-admin.pager :list="$listPage" target="settingsList" :previous="$previous" :next="$next" :first="$first" />
        </div>
    </x-card>
</x-layouts.admin>
