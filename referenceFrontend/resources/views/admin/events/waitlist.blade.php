{{--
    The event's waiting list, on the admins' page of it (admin/events/show.blade.php, EVT-31), drawn only
    where the event has one, for an admin the API says may see every registration ($waitlist,
    App\Http\Controllers\Admin\Events\EventWaitlist): which way it gives out a seat that frees, then each
    person waiting in the order they joined, by name where the server gives it, or by the email address of
    a place made without signing in, with since when, and whether a seat is offered to them and until
    when. With nobody: "Nobody is waiting." A refusal of the list is drawn in the server's words. It is
    drawn in the part #eventWaitlist, always, so a registration's Cancel can redraw it.
--}}
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Api\ShownRefusal')
<div id="eventWaitlist" data-mh-part>
@if ($waitlist !== null)
    <section class="card mt-3" aria-labelledby="waitlistTitle" data-testid="waitlist">
        <div class="card-header">
            <h2 class="card-title" id="waitlistTitle">Waiting list</h2>
        </div>
        <div class="card-body pb-0">
            <p data-testid="waitlistWay">{{ EventWords::waitlistMode($event->waitlistMode) }}</p>
        </div>
        @if ($waitlist instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$waitlist" /></div>
        @elseif ($waitlist === [])
            <div class="card-body pt-0"><x-empty icon="calendar-event" testid="nobodyWaiting">Nobody is waiting.</x-empty></div>
        @else
            <x-table label="Waiting list" :headings="['Position', 'Person', 'Since', 'Seat offered']">
                @foreach ($waitlist as $entry)
                    <tr data-testid="waitlistRow">
                        <td>{{ $entry->position ?? '—' }}</td>
                        <td>
                            @if ($entry->person !== null)
                                <a href="{{ route('admin.people.show', ['personId' => $entry->person->id]) }}">{{ $entry->person->name }}</a>
                            @else
                                {{ $entry->email ?? '—' }}
                            @endif
                        </td>
                        <td><x-moment :at="$entry->createdAt" /></td>
                        <td>
                            @if (\App\Http\Controllers\Public\Events\WaitlistWords::offered($entry))
                                Until <x-moment :at="$entry->offerExpiresAt" />
                            @else
                                No
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </section>
@endif
</div>
