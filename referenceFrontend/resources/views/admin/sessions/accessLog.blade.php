{{--
    Who came in on the class's passes, on the admins' page of a session people register for here
    (admin/sessions/show.blade.php, EVT-37), as $accessLog says (App\Http\Controllers\Admin\Sessions\SessionAccessLog):
    every scan of a pass of a registration for it, newest first, a page at a time: when, who, where (the
    tool, or the area), the type of credential and the answer, "Allowed" or why it was refused
    (App\Support\Admin\SessionAccessWords, App\Support\Admin\AccessRecordWords). A door kept unlocked by
    itself for the session (EVT-39) is a row like the others, its door the place, and its answer the tag
    Unlocked with until when. Each cell is what the server
    gave this caller, and one it gave as null is a dash; nothing scanned is ever drawn. "Nobody has scanned
    in for this class yet." for none. For an admin who may not call listSessionAccessRecords, the
    card's one control, Show who came in, is drawn disabled with the kit's sentence and nothing is read.
    Where the server asks the admin to confirm it is them first, the card says so, and Show who came in
    opens the page again by its address to ask it. A refusal of the log is drawn in the server's words.
    The card is the part #eventAccessLog, and its pager redraws it in place.
--}}
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\Sessions\SessionAccessLog')
@use('App\Support\Admin\AccessRecordWords')
@use('App\Support\Admin\SessionAccessWords')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<section id="eventAccessLog" data-mh-part class="card mt-3" aria-labelledby="eventAccessLogTitle" data-testid="eventAccessLog">
    <div class="card-header">
        <h2 class="card-title" id="eventAccessLogTitle">Access log</h2>
        @if (! $accessLog['shown'] || $accessLog['confirmFirst'])
            <div class="card-actions">
                <x-button small :href="(route('admin.sessions.show', ['sessionId' => $session->id, SessionAccessLog::SHOW => '1'])).'#eventAccessLog'" testid="showAccessLog" data-mh-page operation="listSessionAccessRecords">Show who came in</x-button>
            </div>
        @endif
    </div>
    @if (! $accessLog['shown'])
        <div class="card-body"><p class="text-secondary mb-0">{{ \App\Support\Kit\NoPermission::WORDS }}</p></div>
    @elseif ($accessLog['confirmFirst'])
        <div class="card-body"><p class="mb-0" data-testid="accessLogConfirmFirst">{{ SessionAccessWords::CONFIRM_FIRST }}</p></div>
    @elseif ($accessLog['refused'] !== null)
        <div class="card-body"><x-refusal :refusal="$accessLog['refused']" /></div>
    @elseif ($accessLog['list']->items === [])
        <div class="card-body"><x-empty icon="qrcode" testid="noAccessLog">{{ SessionAccessWords::NO_SCANS }}</x-empty></div>
    @else
        <x-table label="Access log" :headings="['When', 'Who', 'Where', 'Credential', 'Answer']">
            @foreach ($accessLog['list']->items as $record)
                @php
                    $credential = AccessRecordWords::credentialType($record->credentialType);
                    $where = $record->tool?->name ?? $record->area?->name;
                @endphp
                <tr data-testid="accessLogRow" data-id="{{ $record->id }}">
                    <td><x-moment :at="$record->checkedAt" /></td>
                    <td data-testid="accessLogWho">{{ $record->person?->name ?? '—' }}</td>
                    <td data-testid="accessLogWhere">{{ $where ?? '—' }}</td>
                    <td data-testid="accessLogCredential">{{ $credential === '' ? '—' : $credential }}</td>
                    <td data-testid="accessLogAnswer">
                        @if ($record->action === \App\ApiClient\AccessAction::Unlock)
                            <x-status tone="warning" data-testid="accessLogUnlock">{{ AccessRecordWords::action($record->action) }}</x-status>
                            @if ($record->unlockedUntil !== null)
                                {{ SessionAccessWords::UNLOCKED_UNTIL }} {{ AccessRecordWords::until($record->unlockedUntil, $moments->zone()) }}
                            @endif
                        @else
                            <x-status :tone="$record->allowed ? Tone::Success : Tone::Danger">{{ SessionAccessWords::answer($record) }}</x-status>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
        <x-pager target="eventAccessLog" :list="$accessLog['list']" :cursor="$accessLog['list']->nextCursor" :name="SessionAccessLog::CURSOR" label="More of the access log" footer />
    @endif
</section>
