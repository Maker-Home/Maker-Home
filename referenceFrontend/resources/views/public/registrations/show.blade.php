{{--
    The page the link that manages a registration opens (App\Http\Controllers\Public\Registrations\ShowManagedRegistration):
    the event, who is registered, how it stands, what was paid, and when and where; until the address the
    confirmation went to is confirmed the server names nobody, so the card is "A seat at" the event and says
    when the name shows in place of who is coming; then "Cancel my
    registration" behind a box that first says what is given back, where it may still be canceled, or that
    it is too late once the event has started. A move or a canceling of the event is said in one sentence.
    Where the browser holds no token for the registration, or the link has stopped, it says to open the
    link from the email again, or to sign in. Under how it stands, where the registration answers them,
    "Checked in" with the time, "Completed" and "No-show" (App\Support\Portal\AttendanceWords), and, for
    one canceled whose money is not refunded yet, how much and that the treasurer will refund it. Then what
    it rests on and what depends on it (portal.registrations.onItsWay); the cancel box warns of the later
    registrations it cancels too, and its button says so ($later, portal.registrations.cancelLater). Store
    items where the event lists any ($itemIds, portal.registrations.storeItems). The
    page is the link's one record, and canceling may give money back: its confirm is a page of its own
    (`page`), and the page is drawn again with what it did.
--}}
@use('App\Http\Controllers\Public\Events\Guests')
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
        <x-card :title="$registration->person === null ? 'A seat at '.$registration->event->name : $registration->event->name" id="manageEventTitle" testid="manageRegistration">
            <p data-testid="manageState">{{ $stateWords }}</p>
            @if (\App\Http\Controllers\Portal\Registrations\RegistrationsReader::refundOwedWords($registration) !== null)
                <p data-testid="manageRefundOwed">{{ \App\Http\Controllers\Portal\Registrations\RegistrationsReader::refundOwedWords($registration) }}</p>
            @endif
            @php($attendanceWords = AttendanceWords::of($registration, $moments->zone()))
            @if ($attendanceWords !== [])
                <p data-testid="manageAttendance">{{ implode(' · ', $attendanceWords) }}</p>
            @endif
            @include('portal.registrations.onItsWay', ['restsOn' => $registration->restsOn, 'heldUp' => $registration->heldUp])
            @include('portal.registrations.storeItems', ['eventId' => $registration->event->id, 'itemIds' => $itemIds])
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
            @if ($cancel === 'cancel')
                <x-confirm-action id="manageCancel" testid="manageCancel" label="Cancel my registration" title="Cancel your registration?"
                                  :confirm="$later['later'] === [] ? 'Cancel my registration' : OnItsWayWords::button($later['later'])" keep-label="Keep my registration" :keep="route('registrationLinks.show', ['eventRegistrationId' => $registration->id], false)"
                                  :action="route('registrationLinks.cancel', ['eventRegistrationId' => $registration->id])" :open="$faults->refusalFor(ShowManagedRegistration::FORM) !== null || $later['refused']" level="3" page
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowManagedRegistration::FORM, $registration->etag)">
                    <x-slot:fields>
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    </x-slot:fields>
                    <p class="mb-0" data-testid="manageGivenBack">{{ $givenBack }}</p>
                    @include('portal.registrations.cancelLater', ['later' => $later['later']])
                </x-confirm-action>
            @elseif ($cancel === 'tooLate')
                <p class="mb-0" data-testid="manageTooLate">{{ ShowManagedRegistration::TOO_LATE }}</p>
            @endif
        </x-card>
    @endif
</x-layouts.public>
