{{--
    The system's settings (App\Http\Controllers\Admin\Settings\ListSettings), under what the organization
    calls itself and how it counts time and money. Each key opens the setting's own page.
--}}
<x-layouts.admin title="Settings">
    <div class="page-header d-print-none">
        <h1 class="page-title">Settings</h1>
        <p class="text-secondary mb-0">Everything about the organization is a setting. Open one to change it.</p>
    </div>
    <x-admin-notices :done="$done" :refusal="$refusal" />
    <div class="row row-cards">
        <div class="col-12">
            <section class="card" aria-labelledby="organizationTitle" data-testid="organization">
                <div class="card-header"><h2 class="card-title" id="organizationTitle">The organization</h2></div>
                <div class="card-body">
                    @if ($organization === null)
                        <p class="mb-0 text-secondary">The organization could not be read just now.</p>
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
                </div>
            </section>
        </div>
        <div class="col-12">
            <section class="card" aria-labelledby="settingsTitle" data-testid="settings">
                <div class="card-header"><h2 class="card-title" id="settingsTitle">Every setting</h2></div>
                @if ($listRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
                @elseif ($settings === [])
                    <div class="card-body"><p class="mb-0 text-secondary">There are no settings on this page.</p></div>
                @else
                    <div class="table-responsive" tabindex="0" role="region" aria-label="The settings, which scroll sideways on a narrow screen">
                        <table class="table card-table table-vcenter">
                            <thead>
                                <tr>
                                    <th scope="col">Setting</th>
                                    <th scope="col">Value</th>
                                    <th scope="col">Changed in place</th>
                                    <th scope="col">Last changed</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($settings as $setting)
                                    <tr data-testid="setting" data-key="{{ $setting->key }}">
                                        <td><a href="{{ route('admin.settings.show', ['settingKey' => $setting->key]) }}">{{ $setting->key }}</a></td>
                                        <td>@include('admin.settings.value', ['setting' => $setting])</td>
                                        <td>{{ $setting->structured ? 'Yes, part by part' : 'No, replaced whole' }}</td>
                                        <td><x-moment :at="$setting->updatedAt" :zone="$zone" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="card-footer">
                    <x-admin.pager :next="$next" :first="$first" />
                </div>
            </section>
        </div>
    </div>
</x-layouts.admin>
