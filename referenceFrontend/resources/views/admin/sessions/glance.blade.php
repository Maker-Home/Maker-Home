{{--
    The At a glance column of a session's page (D317, <x-record-aside>), read from the session the page reads
    and the waiting list it reads ($waitlist), and nothing else. Its cards stand in its `lead`, so on a phone
    they stand above the open section. The status card: the session's status in its tone (<x-status>), with
    "Private" beside it where it is; its day and times in the kit's big line
    (.mh-record-aside__figure); and under it its place and, for a class, its program's name,
    a link to the program. The Summary: Seats, how many are taken of how many, or how the seats stand; Price,
    the lowest, with "members free" where a member pays nothing; and, where people register here, its terms,
    Registration closes, Full refund until and Cancellation fee after deadline, the fee's percent, in the public page's words (TermsWords), as its `effectiveTerms` give them in force;
    each a link to the From the program tab; Waitlist, how many are waiting, where the page read the list; Guests, how many the registrations
    bring, and Attendance, Not taken, Submitted or Closed, each where the read gives the roster's counts, each a
    link to the Registrations tab; Instructors, how many, with how many are not certified where some are not, a
    link to the Session tab; Posted, how many places it is posted to, a link to the Session tab; What
    it asks, in the server's words, or "Nothing"; and Agreements asked, by name or "None", a link to the Session tab. A line whose read was not given is left out. Where
    the session opens doors or tools, a third card, Access: what it opens, and from when to when around the
    session, a link to the From the program tab where the page draws it. Each card is a part of the page (eventGlance,
    eventGlanceSummary, eventGlanceAccess): Save, Discard, Cancel and Publish redraw them all
    (ShowSession::GLANCE), and a press that changes what the Summary counts redraws it (ShowSession::REGISTRATIONS,
    ShowSession::HOLDS, ShowSession::INSTRUCTORS, ShowSession::INSTRUCTORS_AND_PAY, ShowSession::LISTING_MARKS).
--}}
@use('App\ApiClient\SessionListingStatus')
@use('App\ApiClient\SessionSeatsStatus')
@use('App\Http\Controllers\Public\Sessions\TermsWords')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Admin\MoneyWords')
@inject('glanceTime', 'App\Services\Admin\OrganizationTime')
@inject('glanceClock', 'Psr\Clock\ClockInterface')
@php
    $zone = $glanceTime->zone();
    $people = '#eventRegistrationsSection';
    $prices = '#eventProgramSection';
    $teaching = '#eventSessionSection';
    $seats = $session->seats;
    $seatWords = match (true) {
        $seats !== null && $seats->status === SessionSeatsStatus::NotNeeded => 'Nobody registers here',
        $seats !== null && $seats->limit !== null && $seats->left !== null => ($seats->limit - $seats->left).' of '.$seats->limit.' taken',
        $seats !== null && $seats->status === SessionSeatsStatus::NoLimit => $session->registeredCount !== null ? $session->registeredCount.' taken, no limit' : 'No limit',
        default => SessionWords::seats($session),
    };
    $price = SessionWords::lowestPrice($session->pricingLevels ?? []) ?? ($session->lowestPrice !== null ? MoneyWords::money($session->lowestPrice) : null);
    $waiting = is_array($waitlist ?? null) ? count($waitlist) : null;
    $instructorCount = $session->instructors !== null ? count($session->instructors) : null;
    $notCertified = count($session->instructorsNotCertified ?? []);
    $posted = $session->listings !== null ? count(array_filter($session->listings, static fn (object $listing): bool => $listing->status === SessionListingStatus::Posted)) : null;
    $access = $session->access;
    $opens = $access === null ? [] : [...array_map(static fn (object $area): string => $area->name, $access->areas), ...array_map(static fn (object $tool): string => $tool->tool->name, $access->tools)];
    $minutes = static fn (int $seconds): string => intdiv($seconds, 60).' min';
@endphp
<x-record-aside>
    <x-slot:lead>
        <x-card title="Status" id="eventGlanceTitle" part="eventGlance" testid="glanceLead" :level="2">
            @if ($session->state !== null)
                <x-status :tone="SessionWords::stateTone($session->state)" data-testid="glanceStatus">{{ SessionWords::state($session->state) }}</x-status>
            @endif
            @if ($session->private === true)
                <x-status data-testid="glancePrivate">Private</x-status>
            @endif
            <p class="mh-record-aside__figure" data-testid="glanceFigure">{{ SessionWords::when($session, $zone, $glanceClock->now()) }}</p>
            <p class="text-secondary mb-0" data-testid="glanceUnder">{{ SessionWords::place($session->place) }}@if ($session->program !== null) · <a href="{{ route('admin.programs.show', ['programId' => $session->program->id]) }}" data-testid="glanceProgram">{{ $session->program->name }}</a>@endif</p>
        </x-card>
        <x-card title="Summary" id="eventGlanceSummaryTitle" part="eventGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                <dt>Seats</dt><dd data-testid="glanceSeats"><a href="{{ $prices }}">{{ $seatWords }}</a></dd>
                @if ($waiting !== null)
                    <dt>Waitlist</dt><dd data-testid="glanceWaitlist"><a href="{{ $people }}">{{ $waiting === 0 ? 'Nobody waiting' : $waiting.' waiting' }}</a></dd>
                @endif
                @if ($session->registeredGuestCount !== null)
                    <dt>Guests</dt><dd data-testid="glanceGuests"><a href="{{ $people }}">{{ $session->registeredGuestCount === 0 ? 'None' : $session->registeredGuestCount }}</a></dd>
                @endif
                @if ($instructorCount !== null)
                    <dt>Instructors</dt><dd data-testid="glanceInstructors"><a href="{{ $teaching }}">{{ $instructorCount === 0 ? 'None' : $instructorCount }}</a>@if ($notCertified > 0) <x-status tone="warning" data-testid="glanceNotCertified">{{ $notCertified }} not certified</x-status>@endif</dd>
                @endif
                @if ($price !== null)
                    <dt>Price</dt><dd data-testid="glancePrice"><a href="{{ $prices }}">{{ $price }}</a></dd>
                @endif
                @if ($session->effectiveTerms !== null && $session->registration === \App\ApiClient\SessionRegistration::Here)
                    <dt>Registration closes</dt><dd data-testid="glanceCloses"><a href="{{ $prices }}">{{ TermsWords::hoursBefore($session->effectiveTerms->registrationClosesHoursBefore) }}</a></dd>
                    <dt>Full refund until</dt><dd data-testid="glanceFullRefund"><a href="{{ $prices }}">{{ TermsWords::hoursBefore($session->effectiveTerms->cancelHoursBefore) }}</a></dd>
                    <dt>Cancellation fee after deadline</dt><dd data-testid="glanceFeeAfter"><a href="{{ $prices }}">{{ TermsWords::feeAfter($session->effectiveTerms->cancellationFeePercent) }}</a></dd>
                @endif
                @if ($session->registeredCount !== null)
                    <dt>Attendance</dt><dd data-testid="glanceAttendance"><a href="{{ $people }}">{{ $session->attendanceSubmittedAt !== null ? 'Submitted' : ($session->teachingClosedAt !== null ? 'Closed' : 'Not taken') }}</a></dd>
                @endif
                @if ($posted !== null)
                    <dt>Posted</dt><dd data-testid="glancePosted"><a href="#eventSessionSection">{{ $posted === 0 ? 'Nowhere' : $posted.' '.($posted === 1 ? 'place' : 'places') }}</a></dd>
                @endif
                <dt>What it asks</dt>
                <dd @class(['mb-0' => $session->agreements === null]) data-testid="glanceAsks">
                    @if (($session->asks ?? []) !== [])
                        <ul class="mb-0 ps-3">
                            @foreach ($session->asks ?? [] as $ask)
                                <li>{{ $ask->words }}</li>
                            @endforeach
                        </ul>
                    @else
                        Nothing
                    @endif
                </dd>
                @if ($session->agreements !== null)
                    <dt>Agreements asked</dt><dd class="mb-0" data-testid="glanceAgreements"><a href="#eventSessionSection">{{ $session->agreements === [] ? 'None' : implode(', ', array_map(static fn (object $sign): string => $sign->title, $session->agreements)) }}</a></dd>
                @endif
            </dl>
        </x-card>
        @if ($opens !== [])
            <x-card title="Access" id="eventGlanceAccessTitle" part="eventGlanceAccess" testid="glanceAccess" :level="2">
                <p class="mb-0" data-testid="glanceAccessLine">@if ($accessChoices !== null)<a href="#eventProgramSection">{{ implode(', ', $opens) }}</a>@else{{ implode(', ', $opens) }}@endif, from {{ $access->startsBeforeSeconds === 0 ? 'the start' : $minutes($access->startsBeforeSeconds).' before the start' }} to {{ $access->endsAfterSeconds === 0 ? 'the end' : $minutes($access->endsAfterSeconds).' after the end' }}</p>
            </x-card>
        @else
            <div id="eventGlanceAccess" data-mh-part hidden></div>
        @endif
    </x-slot:lead>
</x-record-aside>
