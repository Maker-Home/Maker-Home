{{--
    Who is registered, on the admins' page of an event (admin/events/show.blade.php, ADM-1), drawn only
    for an admin the API says may see every registration ($registrants['shown'],
    App\Http\Controllers\Admin\Events\EventRegistrants): each person by name, how their registration
    stands, how many guests they bring, whether they have signed the waiver, and when they registered, the first registered first, a
    page at a time. For an admin who may manage registrations, "Add a person", which leads to finding them
    and then to the form in a modal, and on each registration not canceled "Cancel", an "are you sure" box
    with a reason. A refusal of the list or of a cancel is drawn in the server's words. $registrantKey is
    the cancel box's idempotency key. Under each registration's state, where the server answers them,
    "Checked in 6:02 PM", "Completed" and "No-show" (App\Support\Portal\AttendanceWords). Where the server says
    the admin may take the event's attendance, "Take attendance" leads to its roster ($attendance['take'],
    App\Http\Controllers\Admin\Events\EventAttendance); once it is submitted the card says so with the
    moment ($attendance['submittedAt']). Each row carries the registration's id as its anchor, which an
    item of Needs Attention leads to. Under the name, where the server answers them, a line for each
    certification the registration rests on and one naming the later registrations that depend on it,
    in the third person (CERT-5, App\Support\Portal\OnItsWayWords); before them, for one made with an
    event walk-in code, who let the person in (EVT-40), where the server names them.
--}}
@use('App\Http\Controllers\Admin\Events\CancelRegistrant')
@use('App\Http\Controllers\Admin\Events\EventRegistrants')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\AttendanceWords')
@use('App\Support\Portal\OnItsWayWords')
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@if ($registrants['shown'])
    @php
        $cancelRefused = $faults->refusalFor(CancelRegistrant::FORM);
    @endphp
    <section class="card mt-3" aria-labelledby="registrantsTitle" data-testid="registrants">
        <div class="card-header">
            <h2 class="card-title" id="registrantsTitle">Who is registered</h2>
            @if ($registrants['manage'] || $attendance['take'] !== null)
                <div class="card-actions">
                    @if ($attendance['take'] !== null)
                        <a class="btn btn-outline-primary btn-sm" href="{{ $attendance['take'] }}" data-testid="takeAttendance">Take attendance</a>
                    @endif
                    @if ($registrants['manage'])
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.events.registrations.people', ['eventId' => $event->id]) }}" data-testid="addRegistrant">Add a person</a>
                    @endif
                </div>
            @endif
        </div>
        @if ($attendance['submittedAt'] !== null)
            <div class="card-body pb-0"><p class="mb-0" data-testid="attendanceSubmitted">Attendance submitted <x-moment :at="$attendance['submittedAt']" /></p></div>
        @endif
        @if ($cancelRefused !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$cancelRefused" /></div>
        @endif
        @if ($registrants['refused'] !== null)
            <div class="card-body"><x-refusal :refusal="$registrants['refused']" /></div>
        @elseif ($registrants['list']->items === [])
            <div class="card-body"><x-empty icon="user" testid="noRegistrants">Nobody is registered yet.</x-empty></div>
        @else
            <x-table label="Who is registered" :headings="$registrants['manage'] ? ['Name', 'Status', 'Guests', 'Waiver', 'Registered', 'Cancel'] : ['Name', 'Status', 'Guests', 'Waiver', 'Registered']" :actions="$registrants['manage']">
                @foreach ($registrants['list']->items as $registrant)
                    <tr id="registrant-{{ $registrant->id }}" data-testid="registrant">
                        <td>
                            <a href="{{ route('admin.people.show', ['personId' => $registrant->person->id]) }}">{{ $registrant->person->name }}</a>
                            @if ($registrant->walkInBy !== null)
                                <span class="d-block text-secondary" data-testid="registrantWalkIn">{{ EventRegistrants::walkIn($registrant->walkInBy) }}</span>
                            @endif
                            @foreach (OnItsWayWords::restsOn($registrant->restsOn ?? [], false) as $restsOnLine)
                                <span class="d-block text-secondary" data-testid="registrantRestsOn">{{ $restsOnLine }}</span>
                            @endforeach
                            @if (OnItsWayWords::heldUp(OnItsWayWords::named($registrant->heldUp ?? []), false) !== null)
                                <span class="d-block text-secondary" data-testid="registrantHeldUp">{{ OnItsWayWords::heldUp(OnItsWayWords::named($registrant->heldUp ?? []), false) }}</span>
                            @endif
                        </td>
                        <td>{{ EventRegistrants::state($registrant->state) }}@foreach (AttendanceWords::ofRegistrant($registrant, $organizationTime->zone()) as $attendanceWord)<span class="d-block text-secondary" data-testid="registrantAttendance">{{ $attendanceWord }}</span>@endforeach</td>
                        <td data-testid="registrantGuests">{{ $registrant->guestCount }}</td>
                        <td>{{ EventRegistrants::waiver($registrant->waiverCurrent) }}</td>
                        <td><x-moment :at="$registrant->createdAt" /></td>
                        @if ($registrants['manage'])
                            <td>
                                @if ($registrant->state !== \App\ApiClient\RegistrationState::Canceled)
                                    <x-confirm-action :id="'cancelRegistrant'.$registrant->id" testid="cancelRegistrant" label="Cancel" :title="'Cancel the registration of '.$registrant->person->name.'?'"
                                                      confirm="Cancel it" small :keep="route('admin.events.show', ['eventId' => $event->id], false)"
                                                      :action="route('admin.events.registrations.cancel', ['eventId' => $event->id, 'eventRegistrationId' => $registrant->id])">
                                        <x-slot:fields>
                                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $registrantKey }}">
                                        </x-slot:fields>
                                        <p>Their seat is released, and what they paid is refunded as this registration's terms allow now.</p>
                                        <label class="form-label" for="cancelRegistrantReason{{ $registrant->id }}">Reason (optional)</label>
                                        <textarea class="form-control" id="cancelRegistrantReason{{ $registrant->id }}" name="reason" rows="2" maxlength="500"></textarea>
                                    </x-confirm-action>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager :cursor="$registrants['list']->nextCursor" :name="EventRegistrants::CURSOR" label="More of who is registered" footer />
        @endif
    </section>
@endif
