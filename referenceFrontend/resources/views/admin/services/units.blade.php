{{--
    A service's units (App\Http\Controllers\Admin\Services\ListServiceUnits, SVC-1, SVC-12): $service is the
    service, $units a page of its units, retired ones among them, and $cursor the page's cursor. Each row names
    the unit's number, where it is, whether it is free, held or retired, and who holds a held one: $holders is
    the holding of each held unit by the unit's id, a refusal where the holdings could not be read, or null
    where the person may not list holdings. A number leads to the unit's page. $mayManage draws Add a unit and,
    on a unit not retired, Change, each opening its form in a modal. On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\ServiceWords')
@use('App\Support\Api\ShownRefusal')
@php
    $title = 'Units of '.$service->name;
@endphp
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" :back="route('admin.services.index')" back-label="Services">
        {{ ServiceWords::freeUnits($service) ?? 'This service hands out no numbered units.' }}
        @if ($mayManage && $service->numbered)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.services.units.new', ['serviceId' => $service->id]) }}" data-mh-modal data-testid="addUnit">Add a unit</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    @if ($holders instanceof ShownRefusal)
        <x-refusal :refusal="$holders" />
    @endif
    <x-card title="Units" id="unitsTitle" flush testid="units">
        @if ($units->items === [])
            <x-empty testid="noUnits">No unit yet. Nobody can take this service until its units are added.</x-empty>
        @else
            <x-table label="Units" :headings="[...['Number', 'Location', 'Status', 'Assigned to'], ...($mayManage ? ['Actions'] : [])]" :actions="$mayManage">
                @foreach ($units->items as $unit)
                    @php($holding = is_array($holders) ? ($holders[$unit->id] ?? null) : null)
                    <tr data-testid="unitRow">
                        <td><a href="{{ route('admin.services.unit', ['serviceUnitId' => $unit->id]) }}" data-testid="unitNumber">{{ $unit->number }}</a></td>
                        <td>{{ $unit->location }}</td>
                        <td><span @class(['badge', 'bg-success-lt' => ServiceWords::unitState($unit) === 'Free', 'bg-info-lt' => ServiceWords::unitState($unit) === 'Held', 'bg-secondary-lt' => ServiceWords::unitState($unit) === 'Deleted']) data-testid="unitStatus">{{ ServiceWords::unitState($unit) }}</span></td>
                        <td>
                            @if ($holding !== null)
                                <a href="{{ route('admin.services.holding', ['serviceHoldingId' => $holding->id]) }}" data-testid="unitHolder">{{ $holding->holder->name }}</a>
                                <div class="text-secondary small">{{ ServiceWords::state($holding->state) }}</div>
                            @else
                                —
                            @endif
                        </td>
                        @if ($mayManage)
                            <td>
                                @if ($unit->retiredAt === null)
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.services.unit.edit', ['serviceUnitId' => $unit->id]) }}" data-mh-modal data-testid="changeUnit">Edit<span class="visually-hidden"> unit {{ $unit->number }}</span></a>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.services.units', ['serviceId' => $service->id]) : null" :next="$units->nextCursor !== null ? route('admin.services.units', ['serviceId' => $service->id, 'cursor' => $units->nextCursor]) : null" label="Pages of the units" />
    </x-card>
</x-layouts.admin>
