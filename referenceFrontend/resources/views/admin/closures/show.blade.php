{{--
    One closure (App\Http\Controllers\Admin\Closures\ShowClosure, EVT-27, ADM-1), a record's page with no field
    of its own, under its head (<x-record-head>, the part #closureHead), which stays in view: the way back and
    stepping ($steps), the title "Closure: " and its reason, and in the head's line its status, in its tone. It
    has no Save and no More. While it is $liftable its one main act, Lift the closure, stands where Save would:
    a link to the act's page that lifts it, keeping the place the page was opened from ($kept), drawn disabled
    with $liftRefused where the person may not lift it.

    It is one section, Closure, so the head draws no links. Its Details card: From, Until, Status, Reason,
    Declared by where the answer gives a name, Announcement, and, once lifted, Lifted, Lifted by and Reopening
    announcement, each announcement a link to its page drawn disabled where the person may not read it; and
    its Sessions card: $sessions, the sessions of its period as they now stand, each a link to its page with its
    state, or $eventsRefusal where they could not be listed.
--}}
@use('App\Support\Admin\Closures\ClosureWords')
@use('App\Support\Admin\Sessions\SessionWords')
@php
    $title = 'Closure: '.$closure->reason;
    $tone = ClosureWords::stateTone($closure->state);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="closureHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="closureStatus">{{ ClosureWords::state($closure->state) }}</x-status>
        </x-slot:line>
        @if ($liftable)
            <x-slot:act>
                <x-permitted-action operation="liftClosure" :when="$liftRefused === null" label="Lift the closure" testid="liftClosure" :words="$liftRefused ?? ''" small><x-button variant="primary" small :href="route('admin.closures.reopening', ['closureId' => $closure->id, ...$kept])" testid="liftClosure">Lift the closure</x-button></x-permitted-action>
            </x-slot:act>
        @endif
    </x-record-head>

    <div class="mh-record">
        <x-record-section id="closureSection" title="Closure" testid="sectionClosure">
            <x-card title="Sessions" id="closureSessions" testid="closureSessions" :flush="$sessions !== []" :level="3">
                @if ($eventsRefusal !== null)
                    <x-refusal :refusal="$eventsRefusal" />
                @elseif ($sessions === [])
                    <x-empty icon="calendar-event" testid="noPeriodEvents">No sessions in this period</x-empty>
                @else
                    <x-table label="Sessions in this period" :headings="['Session', 'When', 'Status']">
                        @foreach ($sessions as $session)
                            <tr data-testid="periodEvent">
                                <td><a href="{{ route('admin.sessions.show', ['sessionId' => $session->id()]) }}">{{ $session->title() }}</a></td>
                                <td><x-moment :at="$session->session->startsAt" /></td>
                                <td><x-status :tone="SessionWords::stateTone($session->session->state)">{{ SessionWords::state($session->session->state) }}</x-status></td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
            <x-slot:side>
                <x-card title="Details" id="closureFacts" testid="closureFacts" :level="3">
                    <dl class="mb-0">
                        <dt>From</dt>
                        <dd><x-moment :at="$closure->startsAt" /></dd>
                        <dt>Until</dt>
                        <dd><x-moment :at="$closure->endsAt" /></dd>
                        <dt>Status</dt>
                        <dd><x-status :tone="$tone" data-testid="state">{{ ClosureWords::state($closure->state) }}</x-status></dd>
                        <dt>Reason</dt>
                        <dd data-testid="reason">{{ $closure->reason }}</dd>
                        @if ($closure->declaredBy !== null)
                            <dt>Declared by</dt>
                            <dd data-testid="declaredBy"><x-person-link :person="$closure->declaredBy" /></dd>
                        @endif
                        <dt>Announcement</dt>
                        <dd>
                            <x-permitted-action operation="readAnnouncement" label="Open the announcement" testid="openAnnouncement" small><a href="{{ route('admin.announcements.show', ['announcementId' => $closure->announcementId]) }}" data-testid="openAnnouncement">Open the announcement</a></x-permitted-action>
                        </dd>
                        @if ($closure->liftedAt !== null)
                            <dt>Lifted</dt>
                            <dd data-testid="liftedAt"><x-moment :at="$closure->liftedAt" /></dd>
                            @if ($closure->liftedBy !== null)
                                <dt>Lifted by</dt>
                                <dd data-testid="liftedBy"><x-person-link :person="$closure->liftedBy" /></dd>
                            @endif
                        @endif
                        @if ($closure->reopeningAnnouncementId !== null)
                            <dt>Reopening announcement</dt>
                            <dd>
                                <x-permitted-action operation="readAnnouncement" label="Open the announcement" testid="openReopeningAnnouncement" small><a href="{{ route('admin.announcements.show', ['announcementId' => $closure->reopeningAnnouncementId]) }}" data-testid="openReopeningAnnouncement">Open the announcement</a></x-permitted-action>
                            </dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
        </x-record-section>
    </div>
</x-layouts.admin>
