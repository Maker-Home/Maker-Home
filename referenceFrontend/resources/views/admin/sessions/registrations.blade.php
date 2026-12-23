{{--
    Who is registered, on the admin's page of a session: each person with how their registration stands, a page
    at a time, with "Add a person" in the card's head and Edit option, "Cancel registration" and "Send a new
    pass" on a row (ADM-1, EVT-33, EVT-40, EVT-44, CERT-5). $registrants is the list, drawn only for an admin
    the API says may see every registration, with the payment a canceled registration's money is owed on for an
    admin who may read payments; $registrantKeys and $passKeys each row's idempotency key for its cancel box and
    its new pass, by the registration's id; $passSent the row whose new pass is on its way; $attendance whether
    "Take attendance" is offered, its address, drawn disabled where the server says the admin may not, and the
    moment attendance was submitted; $session the session, whose closing to its instructors the card says with
    the moment. Each row carries the registration's id as its anchor, which an item of Needs Attention leads to,
    and says under the state what the server answers: checked in, completed, no-show, the money not refunded,
    the certifications the registration rests on and the later registrations that depend on it, and who let the
    person in by a walk-in code; a cancel box of linked registrations says which go with it and sends the field
    that cancels them too, a refusal `cancelsLinked` bringing it back open with the warning. Add a person opens
    the search in a modal and then the form in the same modal; each act is drawn disabled for an admin who may
    not make its call; the card is the part #registrantsList, which a Cancel redraws with the summary's seats,
    the waiting list and the seats held, its refusal in its row, or at the top of the card where its row is
    gone. Nothing of a pass is drawn.
--}}
@use('App\ApiClient\Relationship')
@use('App\Http\Controllers\Admin\Sessions\CancelRegistrant')
@use('App\Http\Controllers\Admin\Sessions\SessionRegistrants')
@use('App\Http\Controllers\Admin\Sessions\ReissueRegistrantPass')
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
                    <x-permitted-action :when="$session->mayTakeAttendance === true" label="Take attendance" testid="takeAttendance" small>
                        <x-button small :href="route('admin.sessions.attendance', ['sessionId' => $session->id])" testid="takeAttendance" data-mh-page>Take attendance</x-button>
                    </x-permitted-action>
                @endif
                <x-button small :href="route('admin.sessions.registrations.people', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" modal :target="\App\Http\Controllers\Admin\Sessions\ShowSession::REGISTRATIONS" testid="addRegistrant" operation="registerPersonForSession">Add a person</x-button>
            </div>
        </div>
        <x-kept-line :of="\App\Http\Controllers\Admin\Sessions\CancelRegistrant::REFUNDED" card testid="refunded" />
        @if ($attendance['submittedAt'] !== null)
            <div class="card-body pb-0"><p class="mb-0" data-testid="attendanceSubmitted">Attendance submitted <x-moment :at="$attendance['submittedAt']" /></p></div>
        @elseif ($session->teachingClosedAt !== null)
            <div class="card-body pb-0"><p class="mb-0" data-testid="attendanceClosed">Attendance closed to instructors <x-moment :at="$session->teachingClosedAt" /></p></div>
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
                                <span class="d-block text-secondary" data-testid="registrantWalkIn">{{ SessionRegistrants::walkIn($registrant->walkInBy) }}</span>
                            @endif
                            @foreach (OnItsWayWords::restsOn($registrant->restsOn ?? [], false) as $restsOnLine)
                                <span class="d-block text-secondary" data-testid="registrantRestsOn">{{ $restsOnLine }}</span>
                            @endforeach
                            @if (OnItsWayWords::dependents(OnItsWayWords::named($registrant->linked ?? []), false) !== null)
                                <span class="d-block text-secondary" data-testid="registrantDependsOnThis">{{ OnItsWayWords::dependents(OnItsWayWords::named($registrant->linked ?? []), false) }}</span>
                            @endif
                        </td>
                        <td>{{ SessionRegistrants::state($registrant->state) }}@if (SessionRegistrants::refundOwed($registrant) !== null)<span class="d-block text-secondary" data-testid="registrantRefundOwed">@if (isset($registrants['paymentOf'][$registrant->id]))<a href="{{ route('admin.payments.show', ['paymentId' => $registrants['paymentOf'][$registrant->id]]) }}">{{ SessionRegistrants::refundOwed($registrant) }}</a>@else{{ SessionRegistrants::refundOwed($registrant) }}@endif</span>@endif @foreach (AttendanceWords::ofRegistrant($registrant, $organizationTime->zone()) as $attendanceWord)<span class="d-block text-secondary" data-testid="registrantAttendance">{{ $attendanceWord }}</span>@endforeach</td>
                        <td data-testid="registrantGuests">{{ $registrant->guestCount }}</td>
                        <td data-testid="registrantToSign">{{ SessionRegistrants::toSign($registrant->toSign) }}</td>
                        <td><x-moment :at="$registrant->createdAt" /></td>
                        <td>
                            @if (isset($passKeys[$registrant->id]))
                                @if ($passSent === $registrant->id)
                                    <p class="mb-2" data-testid="registrantPassSent">{{ ReissueRegistrantPass::DONE }}</p>
                                @else
                                    <x-permitted-action operation="reissueRegistrationPass" :relationships="Relationships::named($viewerId, [Relationship::Own->value => [$registrant->person->id]])" label="Send a new pass" testid="registrantNewPass" small>
                                        <x-confirm-action :id="'registrantNewPass'.$registrant->id" testid="registrantNewPass" label="Send a new pass" :title="'Send '.$registrant->person->name.' a new pass?'"
                                                          confirm="Send" tone="primary" small :keep="route('admin.sessions.show', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())], false)"
                                                          :action="route('admin.sessions.registrations.reissuePass', ['sessionId' => $session->id, 'registrationId' => $registrant->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" target="registrantsList">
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
                            @if ($registrant->state !== \App\ApiClient\RegistrationState::Canceled && $session->severalPricingLevels === true)
                                <x-button small class="mb-2" operation="changeRegistrationPricingLevel" :href="route('portal.registrations.option', ['registrationId' => $registrant->id, \App\Http\Controllers\Portal\Registrations\OptionChangePlace::FIELD => \App\Http\Controllers\Portal\Registrations\OptionChangePlace::Admin->value])" modal :target="\App\Http\Controllers\Admin\Sessions\ShowSession::REGISTRATIONS" testid="registrantChangeOption">Edit option</x-button>
                            @endif
                            @if ($registrant->state !== \App\ApiClient\RegistrationState::Canceled)
                                @php($registrantLinked = $linkedCancels->of($registrant->id, $registrant->linked ?? []))
                                <x-permitted-action operation="cancelRegistration" :relationships="Relationships::named($viewerId, [Relationship::Own->value => [$registrant->person->id]])" label="Cancel registration" testid="cancelRegistrant" small>
                                    <x-confirm-action :id="'cancelRegistrant'.$registrant->id" testid="cancelRegistrant" label="Cancel registration" :title="'Cancel the registration of '.$registrant->person->name.'?'"
                                                      :confirm="$registrantLinked['linked'] === [] ? 'Cancel registration' : OnItsWayWords::button($registrantLinked['linked'])" :open="$registrantLinked['refused']" small :keep="route('admin.sessions.show', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())], false)"
                                                      :action="route('admin.sessions.registrations.cancel', ['sessionId' => $session->id, 'registrationId' => $registrant->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" :target="\App\Http\Controllers\Admin\Sessions\ShowSession::REGISTRATIONS"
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
            <x-pager target="registrantsList" :list="$registrants['list']" :cursor="$registrants['list']->nextCursor" :name="SessionRegistrants::CURSOR" label="More of who is registered" footer />
        @endif
    </section>
@endif
