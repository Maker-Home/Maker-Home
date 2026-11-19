{{--
    The person's page of their registrations (App\Http\Controllers\Portal\Registrations\ShowRegistrations,
    POR-8): first what is coming up ($coming), each with when and where, how it stands, and "Cancel my
    registration" behind an "are you sure" box (<x-confirm-action>) that says first what canceling now
    gives back, or, where the server says it may be canceled no more, that it is too late and no cancel,
    or, while the payment goes through, that sentence and no cancel; then the past and
    canceled ones ($earlier), a page at a time, each leading to its event. A part the server refused says
    so in its words ($comingRefused, $earlierRefused); a refusal of a cancel is drawn above the list. Under
    each past registration's state, where it answers them, "Checked in" with the time, "Completed" and
    "No-show" (App\Support\Portal\AttendanceWords). Under "Canceled", where money paid for it is not
    refunded yet, how much, and that the treasurer will refund it (RegistrationsReader::refundOwedWords()). Each registration says what it rests on and what
    depends on it (portal.registrations.onItsWay, from each row as the server lists it), and a cancel box whose registration
    others rest on warns that it cancels them too ($later, by id: portal.registrations.cancelLater).
    $cancelKeys holds the idempotency key each cancel box carries, its own, by the registration's id. Between the two, where the person stands on a
    waiting list, the part "Waiting lists" (portal.registrations.waitlists). Then the card "Your calendar"
    (portal.registrations.calendarFeed), with $madeAddress where an address was just made. Under a past
    no-show's state, Appeal where $appeals offers it, which opens the appeal's form in the modal and redraws
    the past and canceled ones when it closes (ShowRegistrations::EARLIER), or the appeal's status in words
    once one is on file (EVT-22). On a registration not canceled that the server says has a working class
    pass, Send a new pass (portal.registrations.newPass, EVT-33), with $passKeys and $passSent; the pass
    of a registration coming up is known from the list of every registration on the page drawn.

    A cancel acts in place (public/assets/parts.js): its box names what is coming up and the past and
    canceled ones, the parts ShowRegistrations::CANCELED, and its refusal is drawn at the top of what is
    coming up.
--}}
@use('App\Http\Controllers\Public\Events\Guests')
@use('App\Http\Controllers\Portal\Registrations\CancelRegistration')
@use('App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@use('App\Http\Controllers\Portal\Registrations\ShowRegistrations')
@use('App\Http\Controllers\Public\Events\MemberSide')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\AttendanceWords')
@use('App\Support\Portal\OnItsWayWords')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.portal :title="ShowRegistrations::TITLE">
    <x-page-header :title="ShowRegistrations::TITLE" />
    @include('admin.shared.done')

    <x-card title="Upcoming" id="comingTitle" part="comingList" testid="comingRegistrations" class="mb-3" flush>
        @if (CancelRegistration::refusalOf($faults) !== null)
            <div class="card-body pb-0" data-testid="cancelRefused"><x-refusal :refusal="CancelRegistration::refusalOf($faults)" /></div>
        @endif
        @if ($comingRefused !== null)
            <div class="card-body"><x-refusal :refusal="$comingRefused" /></div>
        @elseif ($coming === [])
            <div class="card-body">
                <x-empty icon="calendar-event" testid="nothingComing">
                    You are not registered for anything upcoming.
                    <x-slot:action><a class="btn btn-outline-primary" href="{{ route('portal.home') }}">Classes and events</a></x-slot:action>
                </x-empty>
            </div>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($coming as $row)
                    <li class="list-group-item" data-testid="comingRegistration">
                        <p class="mb-1"><a class="fw-bold" href="{{ $row['href'] }}">{{ $row['title'] }}</a></p>
                        <p class="mb-2 text-secondary">{{ $row['where'] !== null && $row['where'] !== '' ? $row['when'].' · '.$row['where'] : $row['when'] }}</p>
                        @if (($bringing[$row['registrationId']] ?? null) !== null)
                            <p class="mb-2" data-testid="comingBringing">{{ $bringing[$row['registrationId']] }}</p>
                        @endif
                        @include('portal.registrations.onItsWay', ['restsOn' => $row['restsOn'], 'heldUp' => $row['heldUp']])
                        @if ($row['paying'])
                            <p class="mb-0" data-testid="comingPaying">{{ MemberSide::PAYING_WORDS }}</p>
                        @else
                            <p class="mb-2"><span class="badge bg-success-lt">{{ RegistrationsReader::stateWords(\App\ApiClient\RegistrationState::Confirmed) }}</span></p>
                            @if (! $row['cancelable'])
                                <p class="mb-0" data-testid="comingTooLate">{{ MemberSide::TOO_LATE_WORDS }}</p>
                            @else
                                @php($rowLater = $later[$row['registrationId']] ?? ['later' => [], 'refused' => false])
                                <x-confirm-action :id="'cancel'.$row['registrationId']" testid="cancelBox" label="Cancel my registration" :title="'Cancel your registration for '.$row['title'].'?'"
                                                  :confirm="$rowLater['later'] === [] ? 'Cancel my registration' : OnItsWayWords::button($rowLater['later'])" keep-label="Keep my registration" small
                                                  :action="route('portal.registrations.cancel', ['eventRegistrationId' => $row['registrationId']])" :open="$rowLater['refused']"
                                                  :target="\App\Http\Controllers\Portal\Registrations\ShowRegistrations::CANCELED">
                                    <x-slot:fields>
                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $cancelKeys[$row['registrationId']] ?? '' }}">
                                    </x-slot:fields>
                                    <p class="mb-0" data-testid="givenBack">{{ $row['givenBack'] }}</p>
                                    @include('portal.registrations.cancelLater', ['later' => $rowLater['later']])
                                </x-confirm-action>
                            @endif
                        @endif
                        @include('portal.registrations.newPass', ['registrationId' => $row['registrationId']])
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    @include('portal.registrations.waitlists')

    <x-card title="Past and canceled" id="earlierTitle" part="earlierList" testid="earlierRegistrations" flush>
        @if ($earlierRefused !== null)
            <div class="card-body"><x-refusal :refusal="$earlierRefused" /></div>
        @elseif ($earlier === [])
            <div class="card-body"><x-empty icon="calendar-event" testid="nothingEarlier">Nothing yet.</x-empty></div>
        @else
            <x-table label="Past and canceled registrations" :headings="['Event', 'Who', 'Status', 'Registered']">
                @foreach ($earlier as $registration)
                    <tr data-testid="earlierRegistration">
                        <td><a href="{{ route('events.event', ['eventId' => $registration->eventId]) }}">{{ $registration->eventTitle }}</a>@include('portal.registrations.onItsWay', ['restsOn' => $registration->restsOn, 'heldUp' => $registration->heldUp])</td>
                        <td>{{ $registration->person->name }}@if (Guests::words($registration->guestCount) !== null)<span class="d-block text-secondary" data-testid="earlierBringing">{{ Guests::words($registration->guestCount) }}</span>@endif</td>
                        <td>{{ RegistrationsReader::stateWords($registration->state) }}@if (RegistrationsReader::refundOwedWords($registration) !== null)<span class="d-block text-secondary" data-testid="earlierRefundOwed">{{ RegistrationsReader::refundOwedWords($registration) }}</span>@endif @foreach (AttendanceWords::of($registration, $moments->zone()) as $attendanceWord)<span class="d-block text-secondary" data-testid="earlierAttendance">{{ $attendanceWord }}</span>@endforeach
                            @if ($appeals[$registration->id]['offered'] ?? false)
                                <a class="btn btn-sm btn-outline-secondary mt-1" href="{{ route('portal.noShowAppeal.show', ['eventRegistrationId' => $registration->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Registrations\ShowRegistrations::EARLIER }}" data-testid="earlierAppeal">Appeal</a>
                            @elseif (($appeals[$registration->id]['status'] ?? null) !== null)
                                <span class="d-block text-secondary" data-testid="earlierAppealStatus">{{ $appeals[$registration->id]['status'] }}</span>
                            @endif
                            @include('portal.registrations.newPass', ['registrationId' => $registration->id])
                        </td>
                        <td>{{ $moments->show($registration->createdAt) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($earlierRefused === null)
            <x-admin.pager target="earlierList" :cursor="$nextCursor" label="More of your registrations" footer />
        @endif
    </x-card>

    @include('portal.registrations.calendarFeed')
</x-layouts.portal>
