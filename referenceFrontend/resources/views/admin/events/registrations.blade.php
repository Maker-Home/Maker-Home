{{--
    Who is registered, on the admins' page of an event (admin/events/show.blade.php, ADM-1), drawn only
    for an admin the API says may see every registration ($registrants['shown'],
    App\Http\Controllers\Admin\Events\EventRegistrants): each person by name, how their registration
    stands, how many guests they bring, what they still have to sign, and when they registered, the first registered first, a
    page at a time. "Add a person", which opens the search for them in a modal and then the form in the
    same modal, whose save redraws the card as a Cancel does, and on each registration not canceled of an event
    that offers several options, Edit option, which opens App\Http\Controllers\Portal\Registrations\ShowChangePricingLevel
    in the modal and redraws the card as a Cancel does (EVT-44), and on
    each registration not canceled "Cancel registration", an "are you sure" box with a reason, each drawn disabled for an
    admin who may not make its call (registerPersonForEvent, cancelEventRegistration). A refusal of the list or of a cancel is drawn in the server's words. $registrantKeys holds
    each row's cancel box's idempotency key, by the registration's id ($registrantKeys), each row its own. Under each registration's state, where the server answers them,
    "Checked in 6:02 PM", "Completed" and "No-show" (App\Support\Portal\AttendanceWords), and, for one canceled whose
    money is not refunded yet, "$25.00 not refunded yet", leading to the payment it is owed on for an admin who may
    read payments ($registrants['paymentOf'], EventRegistrants::refundOwed()). Where the server says
    the admin may take the event's attendance, "Take attendance" leads to its roster, a page of its own
    (data-mh-page) as the roster of each meeting is ($attendance['take'],
    App\Http\Controllers\Admin\Events\EventAttendance), drawn disabled where the server says they may not
    ($attendance['offered'] and no address), and left out where the server does not say; once it is submitted the card says so with the
    moment ($attendance['submittedAt']). Each row carries the registration's id as its anchor, which an
    item of Needs Attention leads to. Under the name, where the server answers them, a line for each
    certification the registration rests on and one naming the later registrations that depend on it,
    in the third person (CERT-5, App\Support\Portal\OnItsWayWords). Where registrations of the person are
    linked to it, its cancel box says in the third person which go with it, its button reads "Cancel both"
    or "Cancel all 3", and it sends the field that cancels them too (portal.registrations.cancelLinked); a
    refusal cancelsLinked, where the list changed since the row was drawn, brings the box back open with
    the warning (App\Http\Controllers\Portal\Registrations\LinkedCancels); before them, for one made with an
    event walk-in code, who let the person in (EVT-40), where the server names them. The card is the part
    #registrantsList, and a Cancel redraws it with the summary's seats, the waiting list and the seats
    held (ShowEvent::REGISTRATIONS), its refusal drawn in its row, or at the top of the card where its
    row is no longer drawn. On each row the server says has a working class pass and is not canceled
    ($passKeys, each row's own idempotency key, by the registration's id), "Send a new pass", an "are you
    sure" box that says the pass they have now stops working (EVT-33), drawn disabled for an admin who may
    not call reissueRegistrationPass. It redraws the card, where its row then says the new pass is
    on its way ($passSent), or its refusal in the server's words. Nothing of a pass is drawn.
--}}
@use('App\ApiClient\Relationship')
@use('App\Http\Controllers\Admin\Events\CancelRegistrant')
@use('App\Http\Controllers\Admin\Events\EventRegistrants')
@use('App\Http\Controllers\Admin\Events\ReissueRegistrantPass')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Relationships')
@use('App\Support\Portal\AttendanceWords')
@use('App\Support\Portal\OnItsWayWords')
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@inject('linkedCancels', 'App\Http\Controllers\Portal\Registrations\LinkedCancels')
@if ($registrants['shown'])
    @php
        $shownIds = $registrants['list'] === null ? [] : array_map(static fn ($registrant): string => $registrant->id, $registrants['list']->items);
        $cancelRefused = $faults->form !== null && str_starts_with($faults->form, CancelRegistrant::FORM.'-') && ! in_array(substr($faults->form, strlen(CancelRegistrant::FORM) + 1), $shownIds, true)
            ? $faults->refusal : null;
    @endphp
    <section id="registrantsList" data-mh-part class="card mt-3" aria-labelledby="registrantsTitle" data-testid="registrants">
        <div class="card-header">
            <h2 class="card-title" id="registrantsTitle">Who is registered</h2>
            <div class="card-actions">
                @if ($attendance['offered'])
                    <x-permitted-action :when="$event->mayTakeAttendance === true" label="Take attendance" testid="takeAttendance" small>
                        <x-button small :href="route('admin.events.attendance', ['eventId' => $event->id])" testid="takeAttendance" data-mh-page>Take attendance</x-button>
                    </x-permitted-action>
                @endif
                <x-button small :href="route('admin.events.registrations.people', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" modal :target="\App\Http\Controllers\Admin\Events\ShowEvent::REGISTRATIONS" testid="addRegistrant" operation="registerPersonForEvent">Add a person</x-button>
            </div>
        </div>
        <x-kept-line :of="\App\Http\Controllers\Admin\Events\CancelRegistrant::REFUNDED" card testid="refunded" />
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
            <x-table label="Who is registered" :headings="['Name', 'Status', 'Guests', 'To sign', 'Registered', 'Cancel']" :actions="true">
                @foreach ($registrants['list']->items as $registrant)
                    <tr id="registrant-{{ $registrant->id }}" data-testid="registrant">
                        <td>
                            <x-person-link :person="$registrant->person" />
                            @if ($registrant->walkInBy !== null)
                                <span class="d-block text-secondary" data-testid="registrantWalkIn">{{ EventRegistrants::walkIn($registrant->walkInBy) }}</span>
                            @endif
                            @foreach (OnItsWayWords::restsOn($registrant->restsOn ?? [], false) as $restsOnLine)
                                <span class="d-block text-secondary" data-testid="registrantRestsOn">{{ $restsOnLine }}</span>
                            @endforeach
                            @if (OnItsWayWords::dependents(OnItsWayWords::named($registrant->linked ?? []), false) !== null)
                                <span class="d-block text-secondary" data-testid="registrantDependsOnThis">{{ OnItsWayWords::dependents(OnItsWayWords::named($registrant->linked ?? []), false) }}</span>
                            @endif
                        </td>
                        <td>{{ EventRegistrants::state($registrant->state) }}@if (EventRegistrants::refundOwed($registrant) !== null)<span class="d-block text-secondary" data-testid="registrantRefundOwed">@if (isset($registrants['paymentOf'][$registrant->id]))<a href="{{ route('admin.payments.show', ['paymentId' => $registrants['paymentOf'][$registrant->id]]) }}">{{ EventRegistrants::refundOwed($registrant) }}</a>@else{{ EventRegistrants::refundOwed($registrant) }}@endif</span>@endif @foreach (AttendanceWords::ofRegistrant($registrant, $organizationTime->zone()) as $attendanceWord)<span class="d-block text-secondary" data-testid="registrantAttendance">{{ $attendanceWord }}</span>@endforeach</td>
                        <td data-testid="registrantGuests">{{ $registrant->guestCount }}</td>
                        <td data-testid="registrantToSign">{{ EventRegistrants::toSign($registrant->toSign) }}</td>
                        <td><x-moment :at="$registrant->createdAt" /></td>
                        <td>
                            @if (isset($passKeys[$registrant->id]))
                                @if ($passSent === $registrant->id)
                                    <p class="mb-2" data-testid="registrantPassSent">{{ ReissueRegistrantPass::DONE }}</p>
                                @else
                                    <x-permitted-action operation="reissueRegistrationPass" :relationships="Relationships::named($viewerId, [Relationship::Own->value => [$registrant->person->id]])" label="Send a new pass" testid="registrantNewPass" small>
                                        <x-confirm-action :id="'registrantNewPass'.$registrant->id" testid="registrantNewPass" label="Send a new pass" :title="'Send '.$registrant->person->name.' a new pass?'"
                                                          confirm="Send" tone="primary" small :keep="route('admin.events.show', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())], false)"
                                                          :action="route('admin.events.registrations.reissuePass', ['eventId' => $event->id, 'eventRegistrationId' => $registrant->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" target="registrantsList">
                                            <x-slot:fields>
                                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $passKeys[$registrant->id] }}">
                                            </x-slot:fields>
                                            <p class="mb-0">It goes to the address their confirmation went to, and the pass they have now stops working.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @endif
                                @if ($faults->refusalFor(ReissueRegistrantPass::form($registrant->id)) !== null)
                                    <div class="mt-2" data-testid="registrantNewPassRefused"><x-refusal :refusal="$faults->refusalFor(ReissueRegistrantPass::form($registrant->id))" /></div>
                                @endif
                            @endif
                            @if ($registrant->state !== \App\ApiClient\RegistrationState::Canceled && $event->severalPricingLevels === true)
                                <x-button small class="mb-2" operation="changeEventRegistrationPricingLevel" :href="route('portal.registrations.option', ['eventRegistrationId' => $registrant->id, \App\Http\Controllers\Portal\Registrations\OptionChangePlace::FIELD => \App\Http\Controllers\Portal\Registrations\OptionChangePlace::Admin->value])" modal :target="\App\Http\Controllers\Admin\Events\ShowEvent::REGISTRATIONS" testid="registrantChangeOption">Edit option</x-button>
                            @endif
                            @if ($registrant->state !== \App\ApiClient\RegistrationState::Canceled)
                                @php($registrantLinked = $linkedCancels->of($registrant->id, $registrant->linked ?? []))
                                <x-permitted-action operation="cancelEventRegistration" :relationships="Relationships::named($viewerId, [Relationship::Own->value => [$registrant->person->id]])" label="Cancel registration" testid="cancelRegistrant" small>
                                    <x-confirm-action :id="'cancelRegistrant'.$registrant->id" testid="cancelRegistrant" label="Cancel registration" :title="'Cancel the registration of '.$registrant->person->name.'?'"
                                                      :confirm="$registrantLinked['linked'] === [] ? 'Cancel registration' : OnItsWayWords::button($registrantLinked['linked'])" :open="$registrantLinked['refused']" small :keep="route('admin.events.show', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())], false)"
                                                      :action="route('admin.events.registrations.cancel', ['eventId' => $event->id, 'eventRegistrationId' => $registrant->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" :target="\App\Http\Controllers\Admin\Events\ShowEvent::REGISTRATIONS"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelRegistrant::form($registrant->id), $registrant->etag)">
                                        <x-slot:fields>
                                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $registrantKeys[$registrant->id] }}">
                                        </x-slot:fields>
                                        <p>Their seat is released, and what they paid is refunded as this registration's terms allow now.</p>
                                        @include('portal.registrations.cancelLinked', ['linked' => $registrantLinked['linked'], 'own' => false])
                                        <x-field field="reason" :id="'cancelRegistrantReason'.$registrant->id" label="Reason (optional)" type="textarea" rows="2" maxlength="500" />
                                    </x-confirm-action>
                                </x-permitted-action>
                            @endif
                            @if ($faults->refusalFor(CancelRegistrant::form($registrant->id)) !== null)
                                <div class="mt-2" data-testid="cancelRegistrantRefused"><x-refusal :refusal="$faults->refusalFor(CancelRegistrant::form($registrant->id))" /></div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager target="registrantsList" :list="$registrants['list']" :cursor="$registrants['list']->nextCursor" :name="EventRegistrants::CURSOR" label="More of who is registered" footer />
        @endif
    </section>
@endif
