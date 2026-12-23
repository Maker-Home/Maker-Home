{{--
    The page the link that manages a registration opens (App\Http\Controllers\Public\Registrations\ShowManagedRegistration):
    the session, who is registered, how it stands, what was paid, and when and where; until the address the
    confirmation went to is confirmed the server names nobody, so the card is "A seat at" the session and says
    when the name shows in place of who is coming; then "Cancel my
    registration" behind a box that first says what is given back, where it may still be canceled, or that
    it is too late once the session has started. A move or a canceling of the session is said in one sentence.
    Where the browser holds no token for the registration, or the link has stopped, it says to open the
    link from the email again, or to sign in. Under how it stands, where the registration answers them,
    "Checked in" with the time, "Completed" and "No-show" (App\Support\Portal\AttendanceWords), and, for
    one canceled whose money is not refunded yet, how much and that the treasurer will refund it. Then what
    it rests on and what depends on it (portal.registrations.onItsWay). Where registrations are linked to it
    ($linked), the link cannot cancel them together, so Cancel is drawn disabled with the warning and the words
    that it is done signed in, and Sign in beside them (`codingStandards.md`, Pages); a refusal from the server is drawn in its words. Store
    items where the session lists any ($itemIds, portal.registrations.storeItems). The
    page is the link's one record, and canceling may give money back: its confirm is a page of its own
    (`page`), and the page is drawn again with what it did. Then Messages (EVT-46), a part of its own
    (ShowManagedRegistration::MESSAGES) where the registration has a thread or may start one ($messagesShown):
    the thread newest first ($messages, <x-feature::sessions.message-thread>), "Your message" and Send, which acts in
    place on the part ($messageOpen, its key $messageKey), or "Messages closed {day}." once the class's time for
    messages has passed (portal.registrations.messagesClosed).
--}}
@use('App\Http\Controllers\Public\Sessions\Guests')
@use('App\Http\Controllers\Public\Registrations\ShowManagedRegistration')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\AttendanceWords')
@use('App\Support\Portal\OnItsWayWords')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.public :title="ShowManagedRegistration::TITLE" width="reading" :site-name="$organizationName">
    <x-page-header :title="ShowManagedRegistration::TITLE" />
    @if ($faults->refusalFor(ShowManagedRegistration::FORM) !== null)
        <div data-testid="manageRefused"><x-refusal :refusal="$faults->refusalFor(ShowManagedRegistration::FORM)" /></div>
    @endif
    @if ($registration === null)
        <x-card title="Open the link again" id="manageOpenAgainTitle" testid="manageOpenAgain">
            @if ($readRefusal !== null)
                <x-refusal :refusal="$readRefusal" />
            @endif
            <p>This page needs the link from your confirmation email. Open that link again, or sign in to see your registrations.</p>
            <x-button variant="primary" :href="route('signIn.start', ['returnTo' => '/portal/registrations'])">Sign in</x-button>
        </x-card>
    @else
        <x-card :title="$registration->person === null ? 'A seat at '.$registration->session->name : $registration->session->name" id="manageEventTitle" testid="manageRegistration">
            <p data-testid="manageState">{{ $stateWords }}</p>
            <x-kept-line :of="\App\Http\Controllers\Portal\Registrations\Cancellations::REFUNDED" testid="refunded" />
            @if (\App\Http\Controllers\Portal\Registrations\RegistrationsReader::refundOwedWords($registration) !== null)
                <p data-testid="manageRefundOwed">{{ \App\Http\Controllers\Portal\Registrations\RegistrationsReader::refundOwedWords($registration) }}</p>
            @endif
            @php($attendanceWords = AttendanceWords::of($registration, $moments->zone()))
            @if ($attendanceWords !== [])
                <p data-testid="manageAttendance">{{ implode(' · ', $attendanceWords) }}</p>
            @endif
            @include('portal.registrations.onItsWay', ['restsOn' => $registration->restsOn, 'linked' => $registration->linked])
            @include('portal.registrations.storeItems', ['programId' => $registration->program?->id, 'itemIds' => $itemIds])
            <dl class="mb-3">
                @if ($registration->person === null)
                    <dd data-testid="manageNameLater">{{ ShowManagedRegistration::NAME_LATER }}</dd>
                @else
                    <dt>Attendees</dt>
                    <dd data-testid="manageWho">{{ $registration->person->name }}</dd>
                @endif
                @if (Guests::words($registration->guestCount) !== null)
                    <dd data-testid="manageBringing">{{ Guests::words($registration->guestCount) }}</dd>
                @endif
                @if ($when !== [])
                    <dt>When and where</dt>
                    <dd data-testid="manageWhen">{{ implode(' · ', $when) }}</dd>
                @endif
                @if ($paid !== null)
                    <dt>Price</dt>
                    <dd data-testid="managePaid">{{ $paid }}</dd>
                @endif
            </dl>
            @if ($notice !== null)
                <p data-testid="manageNotice">{{ $notice }}</p>
            @endif
            @if ($cancel === 'cancel' && $linked['linked'] !== [])
                <x-button variant="danger" testid="manageCancelLinked" type="button" disabled>Cancel my registration</x-button>
                <p class="mt-2 mb-2" data-testid="manageLinked">{{ OnItsWayWords::warning($linked['linked']) }} {{ ShowManagedRegistration::LINKED_SIGN_IN }}</p>
                <x-button variant="primary" :href="route('signIn.start', ['returnTo' => '/portal/registrations'])" testid="manageSignIn">Sign in</x-button>
            @elseif ($cancel === 'cancel')
                <x-confirm-action id="manageCancel" testid="manageCancel" label="Cancel my registration" title="Cancel your registration?"
                                  confirm="Cancel my registration" keep-label="Keep my registration" :keep="route('registrationLinks.show', ['registrationId' => $registration->id], false)"
                                  :action="route('registrationLinks.cancel', ['registrationId' => $registration->id])" :open="$faults->refusalFor(ShowManagedRegistration::FORM) !== null || $linked['refused']" level="3" page
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowManagedRegistration::FORM, $registration->etag)">
                    <x-slot:fields>
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    </x-slot:fields>
                    <p class="mb-0" data-testid="manageGivenBack">{{ $givenBack }}</p>
                </x-confirm-action>
            @elseif ($cancel === 'tooLate')
                <p class="mb-0" data-testid="manageTooLate">{{ ShowManagedRegistration::TOO_LATE }}</p>
            @endif
        </x-card>
        @if ($messagesShown)
            <x-card title="Messages" id="manageMessagesTitle" part="manageMessages" testid="manageMessages" class="mt-3">
                <x-feature::sessions.message-thread :rows="$messages" />
                @if ($messageOpen)
                    @if ($faults->refusalFor(ShowManagedRegistration::MESSAGE_FORM) !== null)
                        <div data-testid="manageMessageRefused"><x-refusal :refusal="$faults->refusalFor(ShowManagedRegistration::MESSAGE_FORM)" /></div>
                    @endif
                    <form method="post" action="{{ route('registrationLinks.messages', ['registrationId' => $registration->id]) }}" data-mh-target="manageMessages" data-testid="manageMessageForm">
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $messageKey }}">
                        <x-field :form="ShowManagedRegistration::MESSAGE_FORM" :faults="$faults" field="text" label="Your message" type="textarea" required rows="4" :maxlength="\App\Http\Controllers\Portal\Registrations\ShowRegistrationMessages::MOST" testid="manageMessageText" />
                        <x-button variant="primary" testid="manageMessageSend">Send</x-button>
                    </form>
                @else
                    @include('portal.registrations.messagesClosed', ['open' => false, 'until' => $messagesUntil])
                @endif
            </x-card>
        @endif
    @endif
</x-layouts.public>
