{{--
    One row of the past and canceled registrations, on the person's page of their registrations
    (portal.registrations.index) and on a guardian's page of their child's (portal.registrations.child):
    the event, with each document its class's course carries that the server gives, linked by its title
    (portal.documents.carried), who, how it stands with the money not refunded yet and the attendance in words, and when it
    was made. Under a no-show, Appeal where $appeals offers it, which opens the appeal's form in the modal
    and redraws, when it closes, the past and canceled ones of My registrations (ShowRegistrations::EARLIER),
    or, on the guardian's page, where $appealCarried holds the way back to it, the child's registrations
    (ShowChildRegistrations::LIST); or the appeal's status in words once one is on file (EVT-22). Where
    $acknowledge holds the row's address, which only the guardian's page gives, Acknowledge for the warning
    of a missed class (EVT-21), acting in place on the child's registrations, with its refusal under it. Send a new pass where $passKeys holds the row's key (portal.registrations.newPass).
    Where $signs holds anything still to sign of the row, as the registration's `toSign` names it (a
    class under way that has not ended), "Still to sign:" with each by its title and its link
    (portal.documents.stillToSign), "Sign it" or, on the guardian's page, $signWords; nothing where the
    server names nothing or tells nothing. Given $registration.
--}}
@use('App\Http\Controllers\Public\Events\Guests')
@use('App\Http\Controllers\Portal\Registrations\AcknowledgeChildNoShow')
@use('App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@use('App\Support\Portal\AttendanceWords')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<tr data-testid="earlierRegistration">
    <td><a href="{{ route('events.event', ['eventId' => $registration->eventId]) }}">{{ $registration->eventTitle }}</a>@include('portal.registrations.onItsWay', ['restsOn' => $registration->restsOn, 'heldUp' => $registration->heldUp])
        @include('portal.documents.carried', ['documents' => $registration->documents ?? [], 'links' => $registration->links ?? [], 'layout' => 'lines', 'testid' => 'registrationDocuments'])
        @include('portal.documents.stillToSign', ['toSign' => $signs[$registration->id] ?? [], 'testid' => 'earlierStillToSign'])</td>
    <td>{{ $registration->person->name }}@if (Guests::words($registration->guestCount) !== null)<span class="d-block text-secondary" data-testid="earlierBringing">{{ Guests::words($registration->guestCount) }}</span>@endif</td>
    <td>{{ RegistrationsReader::stateWords($registration->state) }}@if (RegistrationsReader::refundOwedWords($registration) !== null)<span class="d-block text-secondary" data-testid="earlierRefundOwed">{{ RegistrationsReader::refundOwedWords($registration) }}</span>@endif @foreach (AttendanceWords::of($registration, $moments->zone()) as $attendanceWord)<span class="d-block text-secondary" data-testid="earlierAttendance">{{ $attendanceWord }}</span>@endforeach
        @if (isset($acknowledge[$registration->id]))
            <form method="post" action="{{ $acknowledge[$registration->id] }}" class="mt-1" data-mh-target="{{ \App\Http\Controllers\Portal\Registrations\ShowChildRegistrations::LIST }}">
                @csrf
                @method('PUT')
                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), AcknowledgeChildNoShow::form($registration->id), $registration->etag)" />
                <button type="submit" class="btn btn-sm btn-outline-primary" data-testid="earlierAcknowledge">Acknowledge</button>
            </form>
        @endif
        @if ($faults->refusalFor(AcknowledgeChildNoShow::form($registration->id)) !== null)
            <div class="mt-2" data-testid="earlierAcknowledgeRefused"><x-refusal :refusal="$faults->refusalFor(AcknowledgeChildNoShow::form($registration->id))" /></div>
        @endif
        @if (($appeals[$registration->id]['offered'] ?? false) && $appealCarried !== [])
            <a class="btn btn-sm btn-outline-secondary mt-1" href="{{ route('portal.noShowAppeal.show', ['eventRegistrationId' => $registration->id, ...$appealCarried]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Registrations\ShowChildRegistrations::LIST }}" data-testid="earlierAppeal">Appeal</a>
        @elseif ($appeals[$registration->id]['offered'] ?? false)
            <a class="btn btn-sm btn-outline-secondary mt-1" href="{{ route('portal.noShowAppeal.show', ['eventRegistrationId' => $registration->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Registrations\ShowRegistrations::EARLIER }}" data-testid="earlierAppeal">Appeal</a>
        @elseif (($appeals[$registration->id]['status'] ?? null) !== null)
            <span class="d-block text-secondary" data-testid="earlierAppealStatus">{{ $appeals[$registration->id]['status'] }}</span>
        @endif
        @include('portal.registrations.newPass', ['registrationId' => $registration->id])
    </td>
    <td>{{ $moments->show($registration->createdAt) }}</td>
</tr>
