{{--
    The access record for an admin: every check at a reader, newest first, under its list's bar, one row a
    check with the person, the place and the hardware each a link to the list filtered to it (ACC-13,
    ACC-14, EVT-39, HW-16, ADM-1). $records is a page of the API's list and $cursor its cursor, null with
    $listRefusal where the API refused; $bar is the list's bar and $kept the address's filters, for the
    pager. A person, tool, area or piece of hardware the API gave as null is drawn as a dash, since the API
    gives null where there was none and where the caller may not see it; an ask carries the tag Ask, and an
    unlock the tag Unlocked with the session or the person it names and until when.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    use App\Support\Admin\AccessRecordWords;

    $zone = $moments->zone();

    $items = $records !== null ? $records->items : [];
@endphp
<x-layouts.admin title="Access record">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Access record">
        Every scan at a door or a tool, allowed or refused, newest first. Entries cannot be changed or removed.
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])

    <x-list-bar :bar="$bar" label="Access record" class="mb-3" />

    <x-list-bar.results>
        <section class="card" aria-labelledby="accessRecordsTitle" data-testid="accessRecords">
            <div class="card-header"><h2 class="card-title" id="accessRecordsTitle">Scans</h2></div>
            @if ($listRefusal !== null)
                <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
            @elseif ($items === [])
                <x-empty testid="noAccessRecords">No scans found.</x-empty>
            @else
                <x-table label="Scans" :headings="['Time', 'Person', 'Place', 'Result', 'Reason', 'Agreements not asked', 'Credential', 'Hardware']">
                    @foreach ($items as $record)
                        @php
                            $reason = AccessRecordWords::reason($record->reason);
                            $credential = AccessRecordWords::credentialType($record->credentialType);
                            $asked = $record->action === \App\ApiClient\AccessAction::Ask;
                            $unlocked = $record->action === \App\ApiClient\AccessAction::Unlock;
                        @endphp
                        <tr data-testid="accessRecord" data-id="{{ $record->id }}">
                            <td><x-moment :at="$record->checkedAt" /></td>
                            <td data-testid="accessRecordPerson">
                                @if ($record->person !== null)
                                    <x-person-link :person="$record->person" :href="route('admin.accessRecords', ['personId' => $record->person->id])" :data-mh-target="\App\Support\Admin\Lists\ListBar::TARGET" />
                                @else
                                    <span class="text-secondary">—</span>
                                @endif
                            </td>
                            <td data-testid="accessRecordPlace">
                                @if ($record->tool !== null)
                                    <a href="{{ route('admin.accessRecords', ['toolId' => $record->tool->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ $record->tool->name }}</a>
                                @elseif ($record->area !== null)
                                    <a href="{{ route('admin.accessRecords', ['areaId' => $record->area->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ $record->area->name }}</a>
                                @else
                                    <span class="text-secondary">—</span>
                                @endif
                            </td>
                            <td>
                                @if ($unlocked)
                                    @php([$before, $after] = AccessRecordWords::unlockAnswer($record->session !== null, $record->unlockedBy !== null || $record->unlockedByIntegrationKey !== null, $record->unlockedUntil, $zone))
                                    <x-status tone="warning" data-testid="accessRecordUnlock">{{ AccessRecordWords::action($record->action) }}</x-status>
                                    <span data-testid="accessRecordUnlockAnswer">{{ $before }}@if ($record->session !== null)<a href="{{ route('admin.sessions.show', ['sessionId' => $record->session->id]) }}">{{ $record->session->name }}</a>@elseif ($record->unlockedBy !== null)<x-person-link :person="$record->unlockedBy" plain />@elseif ($record->unlockedByIntegrationKey !== null){{ $record->unlockedByIntegrationKey->name }}@endif{{ $after }}</span>
                                @elseif ($record->allowed)
                                    <x-status tone="success">Allowed</x-status>
                                @elseif ($record->reason === \App\ApiClient\AccessReason::SessionEnded)
                                    {{-- A scan off ends a session at a tool: nobody was refused. --}}
                                    <x-status tone="neutral">Ended</x-status>
                                @else
                                    <x-status tone="danger">Refused</x-status>
                                @endif
                                @if ($asked)
                                    <x-status tone="neutral" data-testid="accessRecordAsk">{{ AccessRecordWords::action($record->action) }}</x-status>
                                @endif
                            </td>
                            <td>{{ $reason === '' ? '—' : $reason }}</td>
                            <td data-testid="accessRecordAgreementsNotAsked">{{ $record->agreementsNotAsked ? 'Yes' : '' }}</td>
                            <td data-testid="accessRecordCredential">{{ $credential === '' && ! $asked ? '—' : $credential }}</td>
                            <td data-testid="accessRecordHardware">
                                @if ($record->hardware !== null)
                                    <a href="{{ route('admin.accessRecords', ['hardwareId' => $record->hardware->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ $record->hardware->name }}</a>
                                @else
                                    <span class="text-secondary">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$records" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.accessRecords', $kept) : null"
                           :previous="$records !== null && $records->previousCursor !== null ? route('admin.accessRecords', [...$kept, 'cursor' => $records->previousCursor]) : null"
                           :next="$records !== null && $records->nextCursor !== null ? route('admin.accessRecords', [...$kept, 'cursor' => $records->nextCursor]) : null" label="Pages of the access record" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
