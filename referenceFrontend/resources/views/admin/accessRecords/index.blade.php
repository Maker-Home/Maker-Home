{{--
    The access record (App\Http\Controllers\Admin\AccessRecords\ListAccessRecords, ACC-13, ADM-1): every
    check at a reader, newest first, $records a page of the API's list and $cursor the page's cursor. Over
    it stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\AccessRecords\AccessRecordList): Views, with the saved views of the list's
    report; then one form with When, Allowed, Reason and Action, and under Add filter the person, the tool, the area,
    the hardware and Agreements not asked, sent by its one Apply; then Clear all. A refusal of a saved view's form is shown
    above the bar. $records is null where the API refused, with $listRefusal then, shown above the checks. $kept is
    the address's filters, for the pager.

    Each check is one row of a table that stacks on a phone: when, who, at which tool or area, whether it
    was allowed, why it was refused, Yes where it let in a member the agreements were not asked of (MIG-24),
    the type of credential shown and the hardware that asked. The person,
    the tool or area and the hardware each link to the list with that filter set, which the bar draws as a
    pill. A person, tool, area or piece of hardware the API gave as null is not shown, and the row draws a
    dash in its place: the API gives null where there was none, and where the caller may not see it. A
    reason and a credential's type are worded by App\Support\Admin\AccessRecordWords, as the bar's Reason is.
    A check that was only asked (ACC-14), where nobody was at a door, carries the tag Ask beside its result.
    An ask about a person named by id showed no credential, so its Credential cell is left empty, not a dash.
    A door or a tool kept unlocked by itself (EVT-39, HW-16) carries the tag Unlocked in place of the
    result, with "For" the event's title, a link to its page, and until when; or, for an admin's unlock,
    "By" who unlocked it, a person's name linked to their page where the signed-in person may open it
    (<x-person-link>), or a key by its name, and until when; and "Until" alone where the API names neither,
    which the caller may not see. Its person, reason and credential are dashes.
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
                                    <a href="{{ route('admin.accessRecords', ['personId' => $record->person->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">{{ $record->person->name }}</a>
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
                                    @php([$before, $after] = AccessRecordWords::unlockAnswer($record->event !== null, $record->unlockedBy !== null || $record->unlockedByIntegrationKey !== null, $record->unlockedUntil, $zone))
                                    <x-status tone="warning" data-testid="accessRecordUnlock">{{ AccessRecordWords::action($record->action) }}</x-status>
                                    <span data-testid="accessRecordUnlockAnswer">{{ $before }}@if ($record->event !== null)<a href="{{ route('admin.events.show', ['eventId' => $record->event->id]) }}">{{ $record->event->title }}</a>@elseif ($record->unlockedBy !== null)<x-person-link :id="$record->unlockedBy->id" :name="$record->unlockedBy->name" />@elseif ($record->unlockedByIntegrationKey !== null){{ $record->unlockedByIntegrationKey->name }}@endif{{ $after }}</span>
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
            <x-admin.pager :list="$records" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.accessRecords', $kept) : null"
                           :previous="$records !== null && $records->previousCursor !== null ? route('admin.accessRecords', [...$kept, 'cursor' => $records->previousCursor]) : null"
                           :next="$records !== null && $records->nextCursor !== null ? route('admin.accessRecords', [...$kept, 'cursor' => $records->nextCursor]) : null" label="Pages of the access record" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
