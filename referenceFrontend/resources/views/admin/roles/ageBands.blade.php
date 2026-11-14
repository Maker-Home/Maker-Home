{{--
    The age bands, read only (App\Http\Controllers\Admin\Roles\ShowAgeBands): $ageBands (an AgeBands),
    $settingRefusal (the refused read of the setting, or null) and $maySeeSetting, which links to where
    the bands are changed.
--}}
<x-layouts.admin title="Age bands">
    <div class="page-header d-print-none">
        <h1 class="page-title">Age bands</h1>
        <p class="text-secondary mb-0">Age is worked out from the date of birth. It changes nothing about an account: it is used for the lines on devices, areas and courses, and in the relationships below.</p>
    </div>
    <div class="row row-cards">
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="bandsTitle" data-testid="ageBands">
                <div class="card-header"><h2 class="card-title" id="bandsTitle">The bands</h2></div>
                @if ($settingRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$settingRefusal" /></div>
                @else
                    <div class="list-group list-group-flush">
                        @forelse ($ageBands->bands as $band)
                            <div class="list-group-item">{{ $band }}</div>
                        @empty
                            <div class="list-group-item">The setting holds no bands this page can read.</div>
                        @endforelse
                    </div>
                @endif
                <div class="card-footer">
                    <p class="form-hint mb-2">A band's default line for a new device, area or course comes with the devices, areas and courses.</p>
                    @if ($maySeeSetting)
                        <a class="btn btn-outline-primary" href="{{ route('admin.settings.show', ['settingKey' => \App\Support\Admin\Roles\AgeBands::SETTING]) }}">Change the bands in Settings</a>
                    @endif
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="byAgeTitle" data-testid="permissionsByAge">
                <div class="card-header"><h2 class="card-title" id="byAgeTitle">Permissions a relationship under 18 gives</h2></div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="The permissions, which scroll sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr><th scope="col">Permission</th><th scope="col">Given to</th><th scope="col">Means</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($ageBands->byAge as $row)
                                <tr>
                                    <td><code>{{ $row['permission']->key }}</code></td>
                                    <td>
                                        @foreach ($row['relationships'] as $relationship)
                                            <div>{{ \App\Support\Admin\Roles\AgeBands::meaning($relationship) }}</div>
                                        @endforeach
                                    </td>
                                    <td>{{ $row['permission']->meaning }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3">No permission of the catalogue is given by such a relationship.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</x-layouts.admin>
