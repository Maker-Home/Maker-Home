{{--
    Who is registered, on the admins' page of an event (admin/events/show.blade.php, ADM-1), drawn only
    for an admin the API says may see every registration ($registrants['shown'],
    App\Http\Controllers\Admin\Events\EventRegistrants): each person by name, how their registration
    stands, how many guests they bring, whether they have signed the waiver, and when they registered, the first registered first, a
    page at a time. For an admin who may manage registrations, "Add a person", which leads to finding them
    and then to the form in a modal, and on each registration not canceled "Cancel", an "are you sure" box
    with a reason. A refusal of the list or of a cancel is drawn in the server's words. $registrantKey is
    the cancel box's idempotency key.
--}}
@use('App\Http\Controllers\Admin\Events\CancelRegistrant')
@use('App\Http\Controllers\Admin\Events\EventRegistrants')
@use('App\Support\Admin\IdempotencyKeys')
@if ($registrants['shown'])
    @php
        $cancelRefused = $faults->refusalFor(CancelRegistrant::FORM);
    @endphp
    <section class="card mt-3" aria-labelledby="registrantsTitle" data-testid="registrants">
        <div class="card-header">
            <h2 class="card-title" id="registrantsTitle">Who is registered</h2>
            @if ($registrants['manage'])
                <div class="card-actions">
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.events.registrations.people', ['eventId' => $event->id]) }}" data-testid="addRegistrant">Add a person</a>
                </div>
            @endif
        </div>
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
                    <tr data-testid="registrant">
                        <td><a href="{{ route('admin.people.show', ['personId' => $registrant->person->id]) }}">{{ $registrant->person->name }}</a></td>
                        <td>{{ EventRegistrants::state($registrant->state) }}</td>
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
                                        <p>Their seat is let go, and what they paid is given back as the event's terms give it now.</p>
                                        <label class="form-label" for="cancelRegistrantReason{{ $registrant->id }}">Why, if you want to say</label>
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
