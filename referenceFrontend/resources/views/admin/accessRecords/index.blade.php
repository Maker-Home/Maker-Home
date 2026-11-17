{{--
    The access record (App\Http\Controllers\Admin\AccessRecords\ListAccessRecords): every check at a
    reader, newest first, one page of the API's list at a time, with its filters. Each check is one row of
    a table that stacks on a phone: when, who, at which tool or area, whether it was allowed, why it was
    refused, the type of credential shown and the hardware that asked.

    A person, tool, area or piece of hardware the API gave as null is not shown, and the row draws a dash
    in its place: the API gives null where there was none, and where the caller may not see it. The result,
    the reason and the times are always offered as filters. The person, the tool, the area and the
    hardware are set by the links in a row, so their fields are drawn only while they are set, to be seen
    and cleared. A reason and a credential's type are worded by App\Support\Admin\AccessRecordWords.
--}}
@php
    use App\Support\Admin\AccessRecordWords;

    $typed = [
        'checkedAtFrom' => 'From',
        'checkedAtBefore' => 'Until',
    ];
    // Set by a link in a row, and drawn only while set.
    $setByLinks = [
        'personId' => 'Person',
        'toolId' => 'Tool',
        'areaId' => 'Area',
        'hardwareId' => 'Hardware',
    ];
    $resultChoices = ['' => 'All', 'true' => 'Allowed', 'false' => 'Refused'];
    $reasonChoices = ['' => 'All'];
    foreach ($reasons as $reason) {
        $reasonChoices[$reason->value] = AccessRecordWords::reason($reason);
    }
    $active = count(array_filter($filters, static fn (?string $value): bool => $value !== null && $value !== ''));
@endphp
<x-layouts.admin title="Access record">
    <x-page-header title="Access record">Every scan at a door or a tool, allowed or refused, newest first. Entries cannot be changed or removed.</x-page-header>

    <x-filters :action="route('admin.accessRecords')" id="accessRecordFilters" :active="$active" label="Filter the access record" data-testid="accessRecordFilters">
        @foreach ($setByLinks as $filterName => $filterLabel)
            @continue(($filters[$filterName] ?? '') === '')
            <div>
                <label class="form-label" for="accessRecords-{{ $filterName }}">{{ $filterLabel }}</label>
                <input type="text" class="form-control" id="accessRecords-{{ $filterName }}" name="{{ $filterName }}" value="{{ $filters[$filterName] }}" spellcheck="false">
            </div>
        @endforeach
        @foreach ($typed as $filterName => $filterLabel)
            <div>
                <label class="form-label" for="accessRecords-{{ $filterName }}">{{ $filterLabel }}</label>
                <input type="datetime-local" @class(['form-control', 'is-invalid' => $listRefusal?->concerns($filterName)]) id="accessRecords-{{ $filterName }}" name="{{ $filterName }}" value="{{ $filters[$filterName] ?? '' }}"
                       @if ($listRefusal?->concerns($filterName)) aria-describedby="accessRecords-{{ $filterName }}-error" aria-invalid="true" @endif>
                @if ($listRefusal?->concerns($filterName))
                    <div class="invalid-feedback" id="accessRecords-{{ $filterName }}-error">{{ $listRefusal->fields[$filterName] }}</div>
                @endif
            </div>
        @endforeach
        <x-choices name="allowed" id="accessRecords-allowed" label="Result" :choices="$resultChoices" :value="$filters['allowed'] ?? ''" />
        <div>
            <label class="form-label" for="accessRecords-reason">Reason</label>
            <select class="form-select" id="accessRecords-reason" name="reason">
                @foreach ($reasonChoices as $value => $words)
                    <option value="{{ $value }}" @selected(($filters['reason'] ?? '') === (string) $value)>{{ $words }}</option>
                @endforeach
            </select>
        </div>
        <p class="form-hint mb-0">Times are in the organization's own time zone.</p>
    </x-filters>

    <section class="card" aria-labelledby="accessRecordsTitle" data-testid="accessRecords">
        <div class="card-header"><h2 class="card-title" id="accessRecordsTitle">Scans</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($records === [])
            <x-empty testid="noAccessRecords">
                No scans found.
                @if ($active > 0)
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.accessRecords') }}">Show all scans</a></x-slot:action>
                @endif
            </x-empty>
        @else
            <x-table label="Scans" :headings="['Time', 'Person', 'Place', 'Result', 'Reason', 'Credential', 'Hardware']">
                @foreach ($records as $record)
                    @php
                        $reason = AccessRecordWords::reason($record->reason);
                        $credential = AccessRecordWords::credentialType($record->credentialType);
                    @endphp
                    <tr data-testid="accessRecord" data-id="{{ $record->id }}">
                        <td><x-moment :at="$record->checkedAt" /></td>
                        <td data-testid="accessRecordPerson">
                            @if ($record->person !== null)
                                <a href="{{ route('admin.accessRecords', ['personId' => $record->person->id]) }}">{{ $record->person->name }}</a>
                            @else
                                <span class="text-secondary">—</span>
                            @endif
                        </td>
                        <td data-testid="accessRecordPlace">
                            @if ($record->tool !== null)
                                <a href="{{ route('admin.accessRecords', ['toolId' => $record->tool->id]) }}">{{ $record->tool->name }}</a>
                            @elseif ($record->area !== null)
                                <a href="{{ route('admin.accessRecords', ['areaId' => $record->area->id]) }}">{{ $record->area->name }}</a>
                            @else
                                <span class="text-secondary">—</span>
                            @endif
                        </td>
                        <td>
                            @if ($record->allowed)
                                <span class="badge bg-success-lt">Allowed</span>
                            @else
                                <span class="badge bg-danger-lt">Refused</span>
                            @endif
                        </td>
                        <td>{{ $reason === '' ? '—' : $reason }}</td>
                        <td>{{ $credential === '' ? '—' : $credential }}</td>
                        <td data-testid="accessRecordHardware">
                            @if ($record->hardware !== null)
                                <a href="{{ route('admin.accessRecords', ['hardwareId' => $record->hardware->id]) }}">{{ $record->hardware->name }}</a>
                            @else
                                <span class="text-secondary">—</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :next="$next" :first="$first" footer />
    </section>
</x-layouts.admin>
