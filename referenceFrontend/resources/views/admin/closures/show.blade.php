{{--
    One closure (App\Http\Controllers\Admin\Closures\ShowClosure, EVT-27): $closure's facts, From, Until,
    Status, Reason, Declared by where the answer gives a name, Announcement, and, once lifted, Lifted,
    Lifted by and Reopening announcement, each announcement a link to its page drawn disabled where the
    person may not read announcements ($mayReadAnnouncements); while it is $liftable, Lift the closure,
    which opens its form in a modal over the page and redraws everything under the head (#closureBody),
    drawn disabled with $liftRefused where the person may not lift it; and $events, the events of its
    period as they now stand, each a link to its page with its state, or $eventsRefusal where they could
    not be listed.
--}}
@use('App\Support\Admin\Closures\ClosureWords')
@use('App\Support\Admin\Events\EventWords')
<x-layouts.admin title="Closure">
    <x-page-header title="Closure" :back="route('admin.closures.index')" back-label="Closures" />

    @include('admin.shared.done')
    <div id="closureBody" data-mh-part>
        <x-split>
            <x-slot:side>
                <x-card title="Closure" id="closureFacts" testid="closureFacts">
                    <dl class="mb-0">
                        <dt>From</dt>
                        <dd><x-moment :at="$closure->startsAt" /></dd>
                        <dt>Until</dt>
                        <dd><x-moment :at="$closure->endsAt" /></dd>
                        <dt>Status</dt>
                        <dd><span class="badge {{ ClosureWords::stateBadge($closure->state) }}" data-testid="state">{{ ClosureWords::state($closure->state) }}</span></dd>
                        <dt>Reason</dt>
                        <dd data-testid="reason">{{ $closure->reason }}</dd>
                        @if ($closure->declaredBy !== null)
                            <dt>Declared by</dt>
                            <dd data-testid="declaredBy">{{ $closure->declaredBy->name }}</dd>
                        @endif
                        <dt>Announcement</dt>
                        <dd>
                            <x-permitted-action :when="$mayReadAnnouncements" label="Open the announcement" testid="openAnnouncement" small><a href="{{ route('admin.announcements.show', ['announcementId' => $closure->announcementId]) }}" data-testid="openAnnouncement">Open the announcement</a></x-permitted-action>
                        </dd>
                        @if ($closure->liftedAt !== null)
                            <dt>Lifted</dt>
                            <dd data-testid="liftedAt"><x-moment :at="$closure->liftedAt" /></dd>
                            @if ($closure->liftedBy !== null)
                                <dt>Lifted by</dt>
                                <dd data-testid="liftedBy">{{ $closure->liftedBy->name }}</dd>
                            @endif
                        @endif
                        @if ($closure->reopeningAnnouncementId !== null)
                            <dt>Reopening announcement</dt>
                            <dd>
                                <x-permitted-action :when="$mayReadAnnouncements" label="Open the announcement" testid="openReopeningAnnouncement" small><a href="{{ route('admin.announcements.show', ['announcementId' => $closure->reopeningAnnouncementId]) }}" data-testid="openReopeningAnnouncement">Open the announcement</a></x-permitted-action>
                            </dd>
                        @endif
                    </dl>
                    @if ($liftable)
                        <div class="mt-3">
                            <x-permitted-action :when="$liftRefused === null" label="Lift the closure" testid="liftClosure" :words="$liftRefused ?? ''"><a class="btn btn-primary" href="{{ route('admin.closures.reopening', ['closureId' => $closure->id]) }}" data-mh-modal data-mh-target="closureBody" data-testid="liftClosure">Lift the closure</a></x-permitted-action>
                        </div>
                    @endif
                </x-card>
            </x-slot:side>
            <x-card title="Events" id="closureEvents" testid="closureEvents" :flush="$events !== []">
                @if ($eventsRefusal !== null)
                    <x-refusal :refusal="$eventsRefusal" />
                @elseif ($events === [])
                    <x-empty icon="calendar-event" testid="noPeriodEvents">No events in this period</x-empty>
                @else
                    <x-table label="Events in this period" :headings="['Event', 'When', 'Status']">
                        @foreach ($events as $event)
                            <tr data-testid="periodEvent">
                                <td><a href="{{ route('admin.events.show', ['eventId' => $event->id()]) }}">{{ $event->title() }}</a></td>
                                <td><x-moment :at="$event->meeting->startsAt" /></td>
                                <td><span class="badge {{ EventWords::stateBadge($event->event->state) }}">{{ EventWords::state($event->event->state) }}</span></td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
        </x-split>
    </div>
</x-layouts.admin>
