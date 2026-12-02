{{--
    The Registrations card of the Registrations section of a person's page (EVT-7, EVT-8): each registration of the person's,
    the newest first, with its event, linked to the admin's page of it, and the guests it brings; when the
    event starts, or "No date yet"; when it was made; its status, with the moment of a cancel under it; and
    the person's attendance: completed, Did not complete with the instructor's note where the server gives it
    (EVT-10), attended or a no-show. $registrations is the page of
    listPersonEventRegistrations, ten at a time with the pager in the foot, a ShownRefusal where it was
    refused, or null where the caller may not read the person's registrations, which draws no card. The acts
    on a registration are on its event's page. The card is the part personRegistrations, drawn empty where
    there is no card; the pager redraws both paged cards (ShowPerson::PAGED) and keeps the
    no-shows' cursor.
--}}
@use('App\Http\Controllers\Admin\People\PersonRegistrationsReader')
@use('App\Support\Api\ShownRefusal')
@php
    $value = static fn (\BackedEnum|string|null $field): ?string => $field instanceof \BackedEnum ? (string) $field->value : $field;
    $statusWords = static fn (\BackedEnum|string $state): string => match ($value($state)) {
        'awaitingPayment' => 'Awaiting payment',
        'confirmed' => 'Confirmed',
        'canceled' => 'Canceled',
        default => \App\Support\Admin\Words::of((string) $value($state)),
    };
@endphp
@if ($registrations !== null)
    <section id="personRegistrations" data-mh-part class="card" aria-labelledby="personRegistrationsTitle" data-testid="registrations">
        <div class="card-header"><h2 class="card-title" id="personRegistrationsTitle">Registrations</h2></div>
        @if ($registrations instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$registrations" /></div>
        @elseif ($registrations->items === [])
            <x-empty testid="noRegistrations">No registrations.</x-empty>
        @else
            <x-table label="Registrations" :headings="['Event', 'Starts', 'Registered', 'Status', 'Attendance']">
                @foreach ($registrations->items as $registration)
                    <tr data-testid="registration">
                        <td>
                            <a href="{{ route('admin.events.show', ['eventId' => $registration->event->id]) }}">{{ $registration->event->name }}</a>
                            @if ($registration->guestCount > 0)
                                <span class="text-secondary ms-1" data-testid="registrationGuests">+{{ $registration->guestCount }} {{ $registration->guestCount === 1 ? 'guest' : 'guests' }}</span>
                            @endif
                        </td>
                        <td>
                            @if ($registration->eventStartsAt !== null)
                                <x-moment :at="$registration->eventStartsAt" />
                            @else
                                <span class="text-secondary">No date yet</span>
                            @endif
                        </td>
                        <td><x-moment :at="$registration->createdAt" /></td>
                        <td data-testid="registrationStatus">
                            {{ $statusWords($registration->state) }}
                            @if ($value($registration->state) === 'canceled' && $registration->canceledAt !== null)
                                <div class="text-secondary small"><x-moment :at="$registration->canceledAt" /></div>
                            @endif
                        </td>
                        <td data-testid="registrationAttendance">
                            @if ($registration->completedAt !== null)
                                Completed
                            @elseif ($registration->notCompletedAt !== null || $registration->completionNote !== null)
                                {{ \App\Support\Portal\AttendanceWords::NOT_COMPLETED }}
                                @if ($registration->completionNote !== null)
                                    <div class="text-secondary small" data-testid="registrationCompletionNote">{{ $registration->completionNote }}</div>
                                @endif
                            @elseif ($value($registration->attendance) === 'attended')
                                Attended
                            @elseif ($value($registration->attendance) === 'noShow')
                                No-show
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if (! $registrations instanceof ShownRefusal)
            <x-admin.pager :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :list="$registrations" :cursor="$registrations->nextCursor" :name="PersonRegistrationsReader::CURSOR"
                           :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of the registrations" />
        @endif
    </section>
@else
    <div id="personRegistrations" data-mh-part></div>
@endif
