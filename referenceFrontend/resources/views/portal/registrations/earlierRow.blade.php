{{--
    One row of the past and canceled registrations, on the person's page of their registrations
    (portal.registrations.index) and on a guardian's page of their child's (portal.registrations.child):
    the session, with each document its class's program carries that the server gives, linked by its title
    (portal.documents.carried) and Store items where its session lists any (portal.registrations.storeItems, EVT-45),
    who, how it stands with the money not refunded yet and the attendance in words, and when it
    was made. Under a no-show, Appeal where $appeals offers it, which opens the appeal's form in the modal
    and redraws, when it closes, the past and canceled ones of My registrations (ShowRegistrations::EARLIER),
    or, on the guardian's page, where $appealCarried holds the way back to it, the child's registrations
    (ShowChildRegistrations::LIST); or the appeal's status in words once one is on file (EVT-22). Where
    $acknowledge holds the row's address, which only the guardian's page gives, Acknowledge for the warning
    of a missed class (EVT-21), acting in place on the child's registrations, with its refusal under it. Message the instructor, or "Messages closed {day}."
    once the class's time for messages has passed (portal.registrations.messagesClosed, EVT-46). On the
    person's own page, where the class asked them for a review (EVT-47), "Write a review" with the day it
    closes while it is open, or "Your review" once it is sent, each leading to the review's page
    (portal.sessionReview.show); nothing once it closed unanswered. Send a new pass where $passKeys holds the row's key (portal.registrations.newPass).
    Where $signs holds anything still to sign of the row, as the registration's `toSign` names it (a
    class under way that has not ended), "Still to sign:" with each by its title and its link
    (portal.documents.stillToSign), "Sign it" or, on the guardian's page, $signWords; nothing where the
    server names nothing or tells nothing. Given $registration.
--}}
@use('App\Http\Controllers\Public\Sessions\Guests')
@use('App\Http\Controllers\Portal\Registrations\AcknowledgeChildNoShow')
@use('App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@use('App\Support\Portal\AttendanceWords')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<tr data-testid="earlierRegistration">
    <td><a href="{{ app(\App\Support\Addresses\Addresses::class)->sessionById($registration->session->id) }}">{{ $registration->session->name }}</a>@include('portal.registrations.onItsWay', ['restsOn' => $registration->restsOn, 'linked' => $registration->linked])
        @include('portal.documents.carried', ['documents' => $registration->documents ?? [], 'programLinks' => $registration->programLinks ?? [], 'links' => $registration->links ?? [], 'layout' => 'lines', 'testid' => 'registrationDocuments'])
        @include('portal.documents.stillToSign', ['toSign' => $signs[$registration->id] ?? [], 'testid' => 'earlierStillToSign'])
        @include('portal.registrations.storeItems', ['programId' => $registration->program?->id, 'itemIds' => $registration->itemIds])</td>
    <td>{{ $registration->person->name }}@if (Guests::words($registration->guestCount) !== null)<span class="d-block text-secondary" data-testid="earlierBringing">{{ Guests::words($registration->guestCount) }}</span>@endif</td>
    <td>{{ RegistrationsReader::stateWords($registration->state) }}@if (RegistrationsReader::refundOwedWords($registration) !== null)<span class="d-block text-secondary" data-testid="earlierRefundOwed">{{ RegistrationsReader::refundOwedWords($registration) }}</span>@endif @foreach (AttendanceWords::of($registration, $moments->zone()) as $attendanceWord)<span class="d-block text-secondary" data-testid="earlierAttendance">{{ $attendanceWord }}</span>@endforeach
        @if (isset($acknowledge[$registration->id]))
            <form method="post" action="{{ $acknowledge[$registration->id] }}" class="mt-1" data-mh-target="{{ \App\Http\Controllers\Portal\Registrations\ShowChildRegistrations::LIST }}">
                @csrf
                @method('PUT')
                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), AcknowledgeChildNoShow::form($registration->id), $registration->etag)" />
                <x-button small testid="earlierAcknowledge">Acknowledge</x-button>
            </form>
        @endif
        @if ($faults->refusalFor(AcknowledgeChildNoShow::form($registration->id)) !== null)
            <div class="mt-2" data-testid="earlierAcknowledgeRefused"><x-refusal :refusal="$faults->refusalFor(AcknowledgeChildNoShow::form($registration->id))" /></div>
        @endif
        @if (($appeals[$registration->id]['offered'] ?? false) && $appealCarried !== [])
            <x-button small :href="route('portal.noShowAppeal.show', ['registrationId' => $registration->id, ...$appealCarried])" modal :target="\App\Http\Controllers\Portal\Registrations\ShowChildRegistrations::LIST" testid="earlierAppeal" class="mt-1">Appeal</x-button>
        @elseif ($appeals[$registration->id]['offered'] ?? false)
            <x-button small :href="route('portal.noShowAppeal.show', ['registrationId' => $registration->id])" modal :target="\App\Http\Controllers\Portal\Registrations\ShowRegistrations::EARLIER" testid="earlierAppeal" class="mt-1">Appeal</x-button>
        @elseif (($appeals[$registration->id]['status'] ?? null) !== null)
            <span class="d-block text-secondary" data-testid="earlierAppealStatus">{{ $appeals[$registration->id]['status'] }}</span>
        @endif
        @if ($appealCarried === [] && $registration->sessionReview !== null)
            @if ($registration->sessionReview->state === \App\ApiClient\SessionReviewState::Open)
                <p class="mt-1 mb-0"><x-button small :href="route('portal.sessionReview.show', ['registrationId' => $registration->id])" testid="writeReview">Write a review</x-button>
                    <span class="text-secondary" data-testid="reviewCloses">closes {{ \App\Support\Portal\SessionReviewForm::day($registration->sessionReview->closesAt, $moments->zone()) }}</span></p>
            @elseif ($registration->sessionReview->state === \App\ApiClient\SessionReviewState::Answered)
                <p class="mt-1 mb-0"><x-button small :href="route('portal.sessionReview.show', ['registrationId' => $registration->id])" testid="yourReview">Your review</x-button></p>
            @endif
        @endif
        @if ($registration->mayMessage && $appealCarried !== [])
            <p class="mt-1 mb-0"><x-button small :href="route('portal.registrations.messages', ['registrationId' => $registration->id])" modal :target="\App\Http\Controllers\Portal\Registrations\ShowChildRegistrations::LIST" testid="messageInstructor">{{ \App\Support\Portal\MessageThread::button($registration->messageCount) }}</x-button></p>
        @elseif ($registration->mayMessage)
            <p class="mt-1 mb-0"><x-button small :href="route('portal.registrations.messages', ['registrationId' => $registration->id])" modal :target="\App\Http\Controllers\Portal\Registrations\ShowRegistrations::EARLIER" testid="messageInstructor">{{ \App\Support\Portal\MessageThread::button($registration->messageCount) }}</x-button></p>
        @else
            @include('portal.registrations.messagesClosed', ['open' => false, 'until' => $registration->mayMessageUntil])
        @endif
        @include('portal.registrations.newPass', ['registrationId' => $registration->id])
    </td>
    <td>{{ $moments->show($registration->createdAt) }}</td>
</tr>
