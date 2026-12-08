{{--
    The Violations page (App\Http\Controllers\Admin\Violations\ListViolations, VIO-10, ADM-1): $violations is a
    page of the API's list, the newest that happened first, and $cursor the page's cursor. Over it stands the
    list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Violations\ViolationList): Views, with Counting, At a threshold and Withdrawn,
    the Type and Status filters, Add filter and Clear all. Each row: the day it happened, a link to the
    violation's page with the list's address ($bar->from), so that page steps through this list; its type; the
    person, a link to their page by their name ($people, by id, null where it could not be read); its points; its status, with the day it counts until while it counts; where;
    and who recorded it. On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\ViolationWords')
<x-layouts.admin title="Violations">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Violations" />

    <x-list-bar :bar="$bar" label="Violations" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Violations" id="violationsTitle" flush testid="violations">
            @if ($violations->items === [])
                <x-empty testid="noViolations">No violations</x-empty>
            @else
                <x-table label="Violations" :headings="['Day', 'Type', 'Person', 'Points', 'Status', 'Where', 'Recorded by']">
                    @foreach ($violations->items as $violation)
                        <tr data-testid="violationRow" @class(['text-secondary' => ! ViolationWords::counts($violation)])>
                            <td><a href="{{ route('admin.violations.show', ['violationId' => $violation->id, ...$bar->from]) }}" data-testid="violationLink"><x-moment :at="$violation->occurredAt" day /></a></td>
                            <td>{{ $violation->violationType->name }}</td>
                            <td><a href="{{ route('admin.people.show', ['personId' => $violation->personId]) }}" data-testid="violationPersonLink">{{ $people[$violation->personId] ?? 'Person' }}</a></td>
                            <td>{{ $violation->points ?? '—' }}</td>
                            <td>
                                <x-status :tone="ViolationWords::tone($violation->status)">{{ ViolationWords::status($violation->status) }}</x-status>
                                @if (ViolationWords::counts($violation))<span class="d-block small text-secondary">until <x-moment :at="$violation->countsUntil" day /></span>@endif
                            </td>
                            <td>{{ ViolationWords::place($violation) ?? '—' }}</td>
                            <td>{{ ViolationWords::recordedBy($violation) ?? '—' }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$violations" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.violations.index', $kept) : null"
                           :previous="$violations->previousCursor !== null ? route('admin.violations.index', [...$kept, 'cursor' => $violations->previousCursor]) : null"
                           :next="$violations->nextCursor !== null ? route('admin.violations.index', [...$kept, 'cursor' => $violations->nextCursor]) : null" label="Pages of the violations" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
