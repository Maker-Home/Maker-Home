{{--
    The buttons of a session's waiting list for the person signed in (docs/design.md EVT-31), on the session's
    panel (public/sessions/memberSide.blade.php) and on their page of registrations
    (portal/registrations/waitlists.blade.php). Each is a form that works with script off. $join draws
    "Join the waiting list", nothing paid; otherwise, for the place $entryId: "Take the seat" where
    $offered, which goes on as registering does, and the quiet "Leave the waiting list" behind an "are you
    sure" box, which with a seat offered declines it, carrying the place's version tag $entryTag. $key is the idempotency key of the press that joins
    or takes the seat. $sessionId is the session. Optional: $small draws the buttons small, for a row of a
    list; $registrations says they stand on the page of registrations; $payChoice the ways to pay offered
    for the seat, drawn in "Take the seat" above its button where there is more than one (<x-feature::billing.pay-with>),
    none by default; $who who is attending, drawn in "Take the seat" first where the server names others
    the person may register (public/sessions/attendees.blade.php, with $adultsSign), none by default;
    $levels the sold-out pricing levels whose own waiting lists $join offers, at a session that waits by
    level (docs/design.md EVT-31, App\Support\Sessions\PricingLevelChoices::waitable): one "Join the waiting
    list for VIP" for each, sending the level's id, in place of the one button; none by default;
    $placeLevelId the level of a place in a level's list, whose offered seat is taken at that level, sent
    for each person with no choice drawn (the place's words name it); null by default, where the session's
    several levels are chosen among as the seat is taken.

    Join and Leave act in place (public/assets/parts.js): on the session's page they redraw the member's side
    and the facts (ShowSession::WAITLIST) and come back to it; on the page of registrations Leave redraws its
    part "Waiting lists" (WaitlistsReader::PART) and comes back to that page. "Take the seat" registers, and may go on to pay: it is a page of its
    own (data-mh-page), sent once by the person's own press.
--}}
@use('App\Http\Controllers\Public\Sessions\WaitlistWords')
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
        <form method="post" action="{{ route('sessions.joinWaitlist', ['sessionId' => $sessionId]) }}" @class(['mt-2' => ! $loop->first]) data-mh-target="{{ \App\Http\Controllers\Public\Sessions\ShowSession::WAITLIST }}" data-testid="eventJoinLevelWaitlist">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            <input type="hidden" name="{{ WaitlistWords::LEVEL_FIELD }}" value="{{ $joinLevel->id }}">
            <x-button :small="$small" @class(['w-100' => ! $small])>{{ WaitlistWords::joinLevel((string) $joinLevel->name) }}</x-button>
        </form>
    @endforeach
@elseif ($join)
    <form method="post" action="{{ route('sessions.joinWaitlist', ['sessionId' => $sessionId]) }}" data-mh-target="{{ \App\Http\Controllers\Public\Sessions\ShowSession::WAITLIST }}" data-testid="eventJoinWaitlist">
        @csrf
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-button variant="primary" :small="$small" @class(['w-100' => ! $small])>{{ WaitlistWords::JOIN }}</x-button>
    </form>
@elseif ($entryId !== null)
    @if ($offered)
        <form method="post" action="{{ route('sessions.takeWaitlistSeat', ['sessionId' => $sessionId, 'sessionWaitlistEntryId' => $entryId]) }}" @class(['mb-2' => ! $small, 'd-inline' => $small]) data-mh-page data-testid="eventTakeSeat">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
            @if ($who !== [])
                @include('public.sessions.attendees', ['who' => $who, 'adultsSign' => $adultsSign ?? false, 'idPrefix' => 'takeSeatWho'])
            @endif
            @if ($placeLevelId !== null)
                @foreach (\App\Http\Controllers\Public\Sessions\MemberSides::levelPeople($who) as [$placeKey])
                    <input type="hidden" name="{{ \App\Support\Sessions\PricingLevelChoices::OF_FIELD }}[{{ $placeKey }}]" value="{{ $placeLevelId }}">
                @endforeach
            @elseif (isset($session) && $session instanceof \App\ApiClient\Session)
                @include('public.sessions.levelChoice', ['session' => $session, 'people' => \App\Http\Controllers\Public\Sessions\MemberSides::levelPeople($who), 'idPrefix' => 'takeSeatLevel'])
            @endif
            <x-feature::billing.pay-with :choice="$payChoice" />
            <x-button variant="primary" :small="$small" @class(['w-100' => ! $small])>{{ WaitlistWords::TAKE }}</x-button>
        </form>
    @endif
    @if ($registrations)
        <x-confirm-action :id="'leaveWaitlist'.$entryId" testid="eventLeaveWaitlist" :label="WaitlistWords::LEAVE" :title="WaitlistWords::LEAVE.'?'"
                          :confirm="WaitlistWords::LEAVE" tone="secondary" method="delete" :small="$small" level="3" :target="\App\Http\Controllers\Portal\Registrations\WaitlistsReader::PART"
                          :action="route('sessions.leaveWaitlist', ['sessionId' => $sessionId, 'sessionWaitlistEntryId' => $entryId])"
                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Public\Sessions\MemberSide::WAITLIST_FORM, $entryTag)" />
    @else
        <x-confirm-action :id="'leaveWaitlist'.$entryId" testid="eventLeaveWaitlist" :label="WaitlistWords::LEAVE" :title="WaitlistWords::LEAVE.'?'"
                          :confirm="WaitlistWords::LEAVE" tone="secondary" method="delete" :small="$small" level="3" :target="\App\Http\Controllers\Public\Sessions\ShowSession::WAITLIST"
                          :action="route('sessions.leaveWaitlist', ['sessionId' => $sessionId, 'sessionWaitlistEntryId' => $entryId])"
                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Public\Sessions\MemberSide::WAITLIST_FORM, $entryTag)" />
    @endif
@endif
