{{--
    The buttons of an event's waiting list for the person signed in (docs/design.md EVT-31), on the event's
    panel (public/events/memberSide.blade.php) and on their page of registrations
    (portal/registrations/waitlists.blade.php). Each is a form that works with script off. $join draws
    "Join the waiting list", nothing paid; otherwise, for the place $entryId: "Take the seat" where
    $offered, which goes on as registering does, and the quiet "Leave the waiting list" behind an "are you
    sure" box, which with a seat offered declines it, carrying the place's version tag $entryTag. $key is the idempotency key of the press that joins
    or takes the seat. $eventId is the event. Optional: $small draws the buttons small, for a row of a
    list; $registrations says they stand on the page of registrations; $payChoice the ways to pay offered
    for the seat, drawn in "Take the seat" above its button where there is more than one (<x-pay-with>),
    none by default; $who who is attending, drawn in "Take the seat" first where the server names others
    the person may register (public/events/attendees.blade.php, with $adultsSign), none by default;
    $levels the sold-out pricing levels whose own waiting lists $join offers, at an event that waits by
    level (docs/design.md EVT-31, App\Support\Events\PricingLevelChoices::waitable): one "Join the waiting
    list for VIP" for each, sending the level's id, in place of the one button; none by default;
    $placeLevelId the level of a place in a level's list, whose offered seat is taken at that level, sent
    for each person with no choice drawn (the place's words name it); null by default, where the event's
    several levels are chosen among as the seat is taken.

    Join and Leave act in place (public/assets/parts.js): on the event's page they redraw the member's side
    and the facts (ShowEvent::WAITLIST) and come back to it; on the page of registrations Leave redraws its
    part "Waiting lists" (WaitlistsReader::PART) and comes back to that page. Over the calendar the panel's
    modal draws their answers itself. "Take the seat" registers, and may go on to pay: it is a page of its
    own (data-mh-page), sent once by the person's own press.
--}}
@use('App\Http\Controllers\Public\Events\WaitlistWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $small ??= false;
    $entryTag ??= null;
    $registrations ??= false;
    $payChoice ??= \App\Services\Checkout\PaymentChoice::none();
    $who ??= [];
    $levels ??= [];
    $placeLevelId ??= null;
@endphp
@if ($join && $levels !== [])
    @foreach ($levels as $joinLevel)
        <form method="post" action="{{ route('events.joinWaitlist', ['eventId' => $eventId]) }}" @class(['mt-2' => ! $loop->first]) data-mh-target="{{ \App\Http\Controllers\Public\Events\ShowEvent::WAITLIST }}" data-testid="eventJoinLevelWaitlist">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            <input type="hidden" name="{{ WaitlistWords::LEVEL_FIELD }}" value="{{ $joinLevel->id }}">
            <button type="submit" @class(['btn btn-outline-primary', 'w-100' => ! $small, 'btn-sm' => $small])>{{ WaitlistWords::joinLevel((string) $joinLevel->name) }}</button>
        </form>
    @endforeach
@elseif ($join)
    <form method="post" action="{{ route('events.joinWaitlist', ['eventId' => $eventId]) }}" data-mh-target="{{ \App\Http\Controllers\Public\Events\ShowEvent::WAITLIST }}" data-testid="eventJoinWaitlist">
        @csrf
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <button type="submit" @class(['btn btn-primary', 'w-100' => ! $small, 'btn-sm' => $small])>{{ WaitlistWords::JOIN }}</button>
    </form>
@elseif ($entryId !== null)
    @if ($offered)
        <form method="post" action="{{ route('events.takeWaitlistSeat', ['eventId' => $eventId, 'eventWaitlistEntryId' => $entryId]) }}" @class(['mb-2' => ! $small, 'd-inline' => $small]) data-mh-page data-testid="eventTakeSeat">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            @if ($who !== [])
                @include('public.events.attendees', ['who' => $who, 'adultsSign' => $adultsSign ?? false, 'idPrefix' => 'takeSeatWho'])
            @endif
            @if ($placeLevelId !== null)
                @foreach (\App\Http\Controllers\Public\Events\MemberSides::levelPeople($who) as [$placeKey])
                    <input type="hidden" name="{{ \App\Support\Events\PricingLevelChoices::OF_FIELD }}[{{ $placeKey }}]" value="{{ $placeLevelId }}">
                @endforeach
            @elseif (isset($event) && $event instanceof \App\ApiClient\CalendarEvent)
                @include('public.events.levelChoice', ['event' => $event, 'people' => \App\Http\Controllers\Public\Events\MemberSides::levelPeople($who), 'idPrefix' => 'takeSeatLevel'])
            @endif
            <x-pay-with :choice="$payChoice" />
            <button type="submit" @class(['btn btn-primary', 'w-100' => ! $small, 'btn-sm' => $small])>{{ WaitlistWords::TAKE }}</button>
        </form>
    @endif
    @if ($registrations)
        <x-confirm-action :id="'leaveWaitlist'.$entryId" testid="eventLeaveWaitlist" :label="WaitlistWords::LEAVE" :title="WaitlistWords::LEAVE.'?'"
                          :confirm="WaitlistWords::LEAVE" tone="secondary" method="delete" :small="$small" level="3" :target="\App\Http\Controllers\Portal\Registrations\WaitlistsReader::PART"
                          :action="route('events.leaveWaitlist', ['eventId' => $eventId, 'eventWaitlistEntryId' => $entryId])"
                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Public\Events\MemberSide::WAITLIST_FORM, $entryTag)" />
    @else
        <x-confirm-action :id="'leaveWaitlist'.$entryId" testid="eventLeaveWaitlist" :label="WaitlistWords::LEAVE" :title="WaitlistWords::LEAVE.'?'"
                          :confirm="WaitlistWords::LEAVE" tone="secondary" method="delete" :small="$small" level="3" :target="\App\Http\Controllers\Public\Events\ShowEvent::WAITLIST"
                          :action="route('events.leaveWaitlist', ['eventId' => $eventId, 'eventWaitlistEntryId' => $entryId])"
                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Public\Events\MemberSide::WAITLIST_FORM, $entryTag)" />
    @endif
@endif
