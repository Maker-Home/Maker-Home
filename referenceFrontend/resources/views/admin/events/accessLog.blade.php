{{--
    Who came in on the class's passes, on the admins' page of an event people register for here
    (admin/events/show.blade.php, EVT-37), as $accessLog says (App\Http\Controllers\Admin\Events\EventAccessLog):
    every scan of a pass of a registration for it, newest first, a page at a time: when, who, where (the
    tool, or the area), the type of credential and the answer, "Allowed" or why it was refused
    (App\Support\Admin\EventAccessWords, App\Support\Admin\AccessRecordWords). A door kept unlocked by
    itself for the event (EVT-39) is a row like the others, its door the place, and its answer the tag
    Unlocked with until when. Each cell is what the server
    gave this caller, and one it gave as null is a dash; nothing scanned is ever drawn. "Nobody has scanned
    in for this class yet." for none. For an admin who may not call listEventAccessRecords, the
    card's one control, Show who came in, is drawn disabled with the kit's sentence and nothing is read.
    Where the server asks the admin to confirm it is them first, the card says so, and Show who came in
    opens the page again by its address to ask it. A refusal of the log is drawn in the server's words.
    The card is the part #eventAccessLog, and its pager redraws it in place.
--}}
@use('App\Http\Controllers\Admin\Events\EventAccessLog')
@use('App\Support\Admin\AccessRecordWords')
@use('App\Support\Admin\EventAccessWords')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<section id="eventAccessLog" data-mh-part class="card mt-3" aria-labelledby="eventAccessLogTitle" data-testid="eventAccessLog">
    <div class="card-header">
        <h2 class="card-title" id="eventAccessLogTitle">Access log</h2>
        @if (! $accessLog['shown'] || $accessLog['confirmFirst'])
            <div class="card-actions">
                <x-permitted-action operation="listEventAccessRecords" label="Show who came in" testid="showAccessLog" small>
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.events.show', ['eventId' => $event->id, EventAccessLog::SHOW => '1']) }}#eventAccessLog" data-mh-page data-testid="showAccessLog">Show who came in</a>
                </x-permitted-action>
            </div>
        @endif
    </div>
    @if (! $accessLog['shown'])
        <div class="card-body"><p class="text-secondary mb-0">{{ \App\Support\Kit\NoPermission::WORDS }}</p></div>
    @elseif ($accessLog['confirmFirst'])
        <div class="card-body"><p class="mb-0" data-testid="accessLogConfirmFirst">{{ EventAccessWords::CONFIRM_FIRST }}</p></div>
    @elseif ($accessLog['refused'] !== null)
        <div class="card-body"><x-refusal :refusal="$accessLog['refused']" /></div>
    @elseif ($accessLog['list']->items === [])
        <div class="card-body"><x-empty icon="qrcode" testid="noAccessLog">{{ EventAccessWords::NO_SCANS }}</x-empty></div>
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
                            <span class="badge bg-warning-lt" data-testid="accessLogUnlock">{{ AccessRecordWords::action($record->action) }}</span>
                            @if ($record->unlockedUntil !== null)
                                {{ EventAccessWords::UNLOCKED_UNTIL }} {{ AccessRecordWords::until($record->unlockedUntil, $moments->zone()) }}
                            @endif
                        @else
                            <span @class(['badge', 'bg-success-lt' => $record->allowed, 'bg-danger-lt' => ! $record->allowed])>{{ EventAccessWords::answer($record) }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
        <x-admin.pager target="eventAccessLog" :list="$accessLog['list']" :cursor="$accessLog['list']->nextCursor" :name="EventAccessLog::CURSOR" label="More of the access log" footer />
    @endif
</section>
