{{--
    The system's settings (App\Http\Controllers\Admin\Settings\ListSettings), under the organization's
    name, time zone and currency: every setting on the page, under the kit's filter box (<x-filter-box>),
    which keeps the settings whose name or key holds every word typed, then a card for each group ($groups),
    headed with the admin menu's name for it. Each setting is read by its name in words, with its line under
    it where it has one (App\Support\Admin\SettingWords), and its value with its unit, or the name of the
    plugin or destination its value names ($row['shownAs']), and the name opens the setting's own page with
    the list's address ($from), so the page steps through the list. A setting the search sent drops is drawn
    hidden, and a group with none left. On a phone each row is a block.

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
                        <input type="file" @class(['form-control', 'w-auto', 'mw-100', 'is-invalid' => $logoRefusal !== null]) id="organization-logo" name="{{ SetOrganizationLogo::FILE_FIELD }}"
                               accept="image/png,image/jpeg,image/webp" aria-describedby="organization-logo-hint" required data-testid="logoFile">
                        <x-button variant="primary" testid="uploadLogo" operation="setOrganizationLogo">Upload</x-button>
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
    @if ($listRefusal !== null)
        <div class="mt-3"><x-refusal :refusal="$listRefusal" /></div>
    @elseif ($groups === [])
        <x-card title="Settings" id="settingsTitle" testid="settings" flush class="mt-3">
            <x-empty testid="noSettings">No settings.</x-empty>
        </x-card>
    @else
        <div class="mt-3">
            <x-filter-box for="settingGroups" :action="route('admin.settings')" label="Search the settings" placeholder="Search by name or key" :value="$search"
                          empty="No setting matches." :none="$noMatch" testid="settingsSearch" />
        </div>
        <div id="settingGroups" data-testid="settings">
            @foreach ($groups as $group)
                <x-card :title="$group['title']" :id="'settingGroup-'.$group['key']" flush class="mt-3" data-mh-filter-group :hidden="! $group['kept']" :testid="'settingGroup-'.$group['key']">
                    <x-table :label="$group['title'].' settings'" :headings="['Setting', 'Value', 'Last updated']">
                        @foreach ($group['rows'] as $row)
                            <tr data-testid="setting" data-key="{{ $row['setting']->key }}" data-mh-filter-item data-mh-filter-text="{{ $row['text'] }}" @if (! $row['kept']) hidden @endif>
                                <td>
                                    <a href="{{ route('admin.settings.show', ['settingKey' => $row['setting']->key, ...$from]) }}">{{ $row['name'] }}</a>
                                    @if ($row['hint'] !== null)
                                        <div class="small text-secondary" data-testid="settingHint">{{ $row['hint'] }}</div>
                                    @endif
                                </td>
                                <td>@include('admin.settings.value', ['setting' => $row['setting'], 'shownAs' => $row['shownAs']])</td>
                                <td data-minor><x-moment :at="$row['setting']->updatedAt" /></td>
                            </tr>
                        @endforeach
                    </x-table>
                </x-card>
            @endforeach
        </div>
    @endif
</x-layouts.admin>
