{{--
    One closure (App\Http\Controllers\Admin\Closures\ShowClosure, EVT-27): $closure's facts, From, Until,
    Status, Reason, Announcement, Declared by where the answer gives a name, and, once lifted, Lifted,
    Lifted by and the reopening announcement; $events, the events of its period as they now stand, each a
    link to its page with its state, or $eventsRefusal where they could not be listed; and, while it is
    $liftable, the form that lifts it, with Announcement and $idempotencyKey, which may ask to confirm it is
    you, drawn disabled where the person may not lift it ($mayLift). Lift acts in place: it redraws
    everything under the head (#closureBody), its refusal drawn in its card.
--}}
@use('App\Http\Controllers\Admin\Closures\LiftClosure')
@use('App\Support\Admin\Closures\ClosureWords')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\IdempotencyKeys')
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
                        @if ($closure->liftedAt !== null)
                            <dt>Lifted</dt>
                            <dd data-testid="liftedAt"><x-moment :at="$closure->liftedAt" /></dd>
                            @if ($closure->liftedBy !== null)
                                <dt>Lifted by</dt>
                                <dd data-testid="liftedBy">{{ $closure->liftedBy->name }}</dd>
                            @endif
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="Announcement" id="closureAnnouncement" testid="closureAnnouncement">
                @include('admin.closures.text', ['text' => $closure->announcement, 'testid' => 'announcement'])
            </x-card>
            @if ($closure->reopeningAnnouncement !== null)
                <x-card title="Reopening announcement" id="closureReopening" testid="closureReopening">
                    @include('admin.closures.text', ['text' => $closure->reopeningAnnouncement, 'testid' => 'reopeningAnnouncement'])
                </x-card>
            @endif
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
            @if ($liftable)
                <x-card title="Lift the closure" id="closureLift" testid="closureLift">
                    @include('admin.shared.formRefusal', ['form' => LiftClosure::FORM])
                    <form method="post" action="{{ route('admin.closures.lift', ['closureId' => $closure->id]) }}" data-testid="liftForm" data-mh-target="closureBody">
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), LiftClosure::FORM, $closure->etag)" />
                        @include('admin.shared.field', ['form' => LiftClosure::FORM, 'field' => 'announcement', 'name' => 'announcement', 'label' => 'Announcement', 'type' => 'textarea', 'rows' => 5, 'required' => true, 'hint' => ClosureWords::SENT_TO, 'noPermission' => ! $mayLift])
                        <x-permitted-action :when="$mayLift" label="Lift the closure" testid="liftClosure"><button type="submit" class="btn btn-primary" data-testid="liftClosure">Lift the closure</button></x-permitted-action>
                    </form>
                </x-card>
            @endif
        </x-split>
    </div>
</x-layouts.admin>
