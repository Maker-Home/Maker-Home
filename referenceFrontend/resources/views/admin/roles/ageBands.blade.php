{{--
    The age bands, read only (App\Http\Controllers\Admin\Roles\ShowAgeBands): $ageBands (an AgeBands),
    $settingRefusal (the refused read of the bands, or null), $defaultsRefusal (the refused read of the
    default lines, or null), and links to where the bands and the default lines are changed, drawn
    disabled where the person may not read the settings ($maySeeSetting).
--}}
@use('App\Support\Admin\Roles\AgeBands')
<x-layouts.admin title="Age groups">
    <x-page-header part="tabHead" title="Age groups">
        A person's age group comes from their date of birth. Each device, area and course says what each age group may do there. Age also decides the permissions listed below.
        <x-slot:actions>
            <x-permitted-action :when="$maySeeSetting" label="Edit the age groups in Settings" testid="editAgeGroups">
                <a class="btn btn-outline-primary" href="{{ route('admin.settings.show', ['settingKey' => AgeBands::SETTING]) }}" data-testid="editAgeGroups">Edit the age groups in Settings</a>
            </x-permitted-action>
            <x-permitted-action :when="$maySeeSetting" label="Edit the default lines in Settings" testid="editDefaultLines">
                <a class="btn btn-outline-primary" href="{{ route('admin.settings.show', ['settingKey' => AgeBands::DEFAULT_LINES_SETTING]) }}" data-testid="editDefaultLines">Edit the default lines in Settings</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.roles.tabs')

    <x-tab-panel>
        <div class="row row-cards">
            <div class="col-12 col-xl-5">
                <x-card title="The age groups" id="bandsTitle" testid="ageBands" flush>
                    @if ($settingRefusal !== null)
                        <div class="card-body"><x-refusal :refusal="$settingRefusal" /></div>
                    @elseif ($ageBands->bands === [])
                        <x-empty>The age groups could not be read. Check them in Settings.</x-empty>
                    @else
                        @if ($defaultsRefusal !== null)
                            <div class="card-body"><x-refusal :refusal="$defaultsRefusal" /></div>
                        @endif
                        <div class="list-group list-group-flush">
                            @foreach ($ageBands->bands as $band)
                                <div class="list-group-item" data-testid="ageBand">
                                    {{ $band['band'] }}
                                    @if ($band['line'] !== null)
                                        <div class="text-secondary small">New devices, areas and courses start at: {{ $band['line'] }}</div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-card>
            </div>
            <div class="col-12 col-xl-7">
                <x-card title="Permissions that apply when someone is under 18" id="byAgeTitle" testid="permissionsByAge" flush>
                    @if ($ageBands->byAge === [])
                        <x-empty>No permission applies this way.</x-empty>
                    @else
                        <x-table label="The permissions by relationship" :headings="['Permission', 'Given to']">
                            @foreach ($ageBands->byAge as $row)
                                <tr>
                                    <td>
                                        {{ $row['permission']->meaning }}
                                        <code class="d-block text-secondary small">{{ $row['permission']->key }}</code>
                                    </td>
                                    <td>
                                        @foreach ($row['relationships'] as $relationship)
                                            <div>{{ AgeBands::meaning($relationship) }}</div>
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            </div>
        </div>
    </x-tab-panel>
</x-layouts.admin>
