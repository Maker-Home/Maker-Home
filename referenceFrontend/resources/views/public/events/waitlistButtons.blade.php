{{--
    The buttons of an event's waiting list for the person signed in (docs/design.md EVT-31), on the event's
    panel (public/events/memberSide.blade.php) and on their page of registrations
    (portal/registrations/waitlists.blade.php). Each is a form that works with script off, and each comes
    back to the event's page. $join draws "Join the waiting list", nothing paid; otherwise, for the place
    $entryId: "Take the seat" where $offered, which goes on as registering does, and the quiet "Leave the
    waiting list" behind an "are you sure" box, which with a seat offered declines it. $key is the
    idempotency key of the press that joins or takes the seat. $eventId is the event. Optional: $small
    draws the buttons small, for a row of a list.
--}}
@use('App\Http\Controllers\Public\Events\WaitlistWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $small ??= false;
@endphp
@if ($join)
    <form method="post" action="{{ route('events.joinWaitlist', ['eventId' => $eventId]) }}" data-testid="eventJoinWaitlist">
        @csrf
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <button type="submit" @class(['btn btn-primary', 'w-100' => ! $small, 'btn-sm' => $small])>{{ WaitlistWords::JOIN }}</button>
    </form>
@elseif ($entryId !== null)
    @if ($offered)
        <form method="post" action="{{ route('events.takeWaitlistSeat', ['eventId' => $eventId, 'eventWaitlistEntryId' => $entryId]) }}" @class(['mb-2' => ! $small, 'd-inline' => $small]) data-testid="eventTakeSeat">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            <button type="submit" @class(['btn btn-primary', 'w-100' => ! $small, 'btn-sm' => $small])>{{ WaitlistWords::TAKE }}</button>
        </form>
    @endif
    <x-confirm-action :id="'leaveWaitlist'.$entryId" testid="eventLeaveWaitlist" :label="WaitlistWords::LEAVE" :title="WaitlistWords::LEAVE.'?'"
                      :confirm="WaitlistWords::LEAVE" tone="secondary" method="delete" :small="$small" level="3"
                      :action="route('events.leaveWaitlist', ['eventId' => $eventId, 'eventWaitlistEntryId' => $entryId])" />
@endif
