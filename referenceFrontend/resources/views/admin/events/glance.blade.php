{{--
    The At a glance column of an event's page (D317, <x-record-aside>), read from the event the page reads
    and the waiting list it reads ($waitlist), and nothing else. Its cards stand in its `lead`, so on a phone
    they stand above the open section. The status card: the event's status in its tone (<x-status>), with
    "Private" beside it where it is; its first meeting's day and times in the kit's big line
    (.mh-record-aside__figure), or "No time yet"; and under it its place and, for a class, its course's name,
    a link to the course. The Summary: Seats, how many are taken of how many, or how the seats stand; Price,
    the lowest, with "members free" where a member pays nothing; and, where people register here, its terms,
    Registration closes, Full refund until and Cancellation fee after deadline, the fee's percent, in the public page's words (TermsWords);
    each a link to the Registration and prices tab; Waitlist, how many are waiting, where the page read the list; Guests, how many the registrations
    bring, and Attendance, Not taken, Submitted or Closed, each where the read gives the roster's counts;
    Instructors, how many, with how many are not certified where some are not; each a link to the People
    tab; Posted, how many places it is posted to, a link to the Links and posting tab; and Agreements asked,
    by name or "None", a link to the Who can attend tab. A line whose read was not given is left out. Where
    the event opens doors or tools, a third card, Access: what it opens, and from when to when around each
    meeting, a link to the Access tab where the page draws it. Each card is a part of the page (eventGlance,
    eventGlanceSummary, eventGlanceAccess): Save, Discard, Cancel and Publish redraw them all
    (ShowEvent::GLANCE), and a press that changes what the Summary counts redraws it (ShowEvent::REGISTRATIONS,
    ShowEvent::HOLDS, ShowEvent::INSTRUCTORS, ShowEvent::INSTRUCTORS_AND_PAY, ShowEvent::LISTING_MARKS).
--}}
@use('App\ApiClient\EventListingStatus')
@use('App\ApiClient\EventSeatsStatus')
@use('App\Http\Controllers\Public\Events\TermsWords')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\MoneyWords')
@inject('glanceTime', 'App\Services\Admin\OrganizationTime')
@inject('glanceClock', 'Psr\Clock\ClockInterface')
@php
    $zone = $glanceTime->zone();
    $first = $event->meetings[0] ?? null;
    $people = '#eventPeopleSection';
    $prices = '#eventRegistrationSection';
    $seats = $event->seats;
    $seatWords = match (true) {
        $seats !== null && $seats->status === EventSeatsStatus::NotNeeded => 'Nobody registers here',
        $seats !== null && $seats->limit !== null && $seats->left !== null => ($seats->limit - $seats->left).' of '.$seats->limit.' taken',
        $seats !== null && $seats->status === EventSeatsStatus::NoLimit => $event->registeredCount !== null ? $event->registeredCount.' taken, no limit' : 'No limit',
        default => EventWords::seats($event),
    };
    $price = EventWords::lowestPrice($event->pricingLevels ?? []) ?? ($event->lowestPrice !== null ? MoneyWords::money($event->lowestPrice) : null);
    $waiting = is_array($waitlist ?? null) ? count($waitlist) : null;
    $instructorCount = $event->instructors !== null ? count($event->instructors) : null;
    $notCertified = count($event->instructorsNotCertified ?? []);
    $posted = $event->listings !== null ? count(array_filter($event->listings, static fn (object $listing): bool => $listing->status === EventListingStatus::Posted)) : null;
    $access = $event->access;
    $opens = $access === null ? [] : [...array_map(static fn (object $area): string => $area->name, $access->areas), ...array_map(static fn (object $tool): string => $tool->tool->name, $access->tools)];
    $minutes = static fn (int $seconds): string => intdiv($seconds, 60).' min';
@endphp
<x-record-aside>
    <x-slot:lead>
        <x-card title="Status" id="eventGlanceTitle" part="eventGlance" testid="glanceLead" :level="2">
            @if ($event->state !== null)
                <x-status :tone="EventWords::stateTone($event->state)" data-testid="glanceStatus">{{ EventWords::state($event->state) }}</x-status>
            @endif
            @if ($event->private === true)
                <x-status data-testid="glancePrivate">Private</x-status>
            @endif
            <p class="mh-record-aside__figure" data-testid="glanceFigure">{{ $first !== null ? EventWords::meetingWhen($first, $zone, $glanceClock->now()) : 'No time yet' }}</p>
            <p class="text-secondary mb-0" data-testid="glanceUnder">{{ EventWords::place($event->place) }}@if ($event->course !== null) · <a href="{{ route('admin.courses.show', ['courseId' => $event->course->id]) }}" data-testid="glanceCourse">{{ $event->course->name }}</a>@endif</p>
        </x-card>
        <x-card title="Summary" id="eventGlanceSummaryTitle" part="eventGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                <dt>Seats</dt><dd data-testid="glanceSeats"><a href="{{ $prices }}">{{ $seatWords }}</a></dd>
                @if ($waiting !== null)
                    <dt>Waitlist</dt><dd data-testid="glanceWaitlist"><a href="{{ $people }}">{{ $waiting === 0 ? 'Nobody waiting' : $waiting.' waiting' }}</a></dd>
                @endif
                @if ($event->registeredGuestCount !== null)
                    <dt>Guests</dt><dd data-testid="glanceGuests"><a href="{{ $people }}">{{ $event->registeredGuestCount === 0 ? 'None' : $event->registeredGuestCount }}</a></dd>
                @endif
                @if ($instructorCount !== null)
                    <dt>Instructors</dt><dd data-testid="glanceInstructors"><a href="{{ $people }}">{{ $instructorCount === 0 ? 'None' : $instructorCount }}</a>@if ($notCertified > 0) <x-status tone="warning" data-testid="glanceNotCertified">{{ $notCertified }} not certified</x-status>@endif</dd>
                @endif
                @if ($price !== null)
                    <dt>Price</dt><dd data-testid="glancePrice"><a href="{{ $prices }}">{{ $price }}</a></dd>
                @endif
                @if ($event->terms !== null && $event->registration === \App\ApiClient\EventRegistration::Here)
                    <dt>Registration closes</dt><dd data-testid="glanceCloses"><a href="{{ $prices }}">{{ TermsWords::hoursBefore($event->terms->registrationClosesHoursBefore) }}</a></dd>
                    <dt>Full refund until</dt><dd data-testid="glanceFullRefund"><a href="{{ $prices }}">{{ TermsWords::hoursBefore($event->terms->cancelHoursBefore) }}</a></dd>
                    <dt>Cancellation fee after deadline</dt><dd data-testid="glanceFeeAfter"><a href="{{ $prices }}">{{ TermsWords::feeAfter($event->terms->cancellationFeePercent) }}</a></dd>
                @endif
                @if ($event->registeredCount !== null)
                    <dt>Attendance</dt><dd data-testid="glanceAttendance"><a href="{{ $people }}">{{ $event->attendanceSubmittedAt !== null ? 'Submitted' : ($event->teachingClosedAt !== null ? 'Closed' : 'Not taken') }}</a></dd>
                @endif
                @if ($posted !== null)
                    <dt>Posted</dt><dd data-testid="glancePosted"><a href="#eventLinksSection">{{ $posted === 0 ? 'Nowhere' : $posted.' '.($posted === 1 ? 'place' : 'places') }}</a></dd>
                @endif
                @if ($event->agreements !== null)
                    <dt>Agreements asked</dt><dd class="mb-0" data-testid="glanceAgreements"><a href="#eventAttendSection">{{ $event->agreements === [] ? 'None' : implode(', ', array_map(static fn (object $sign): string => $sign->title, $event->agreements)) }}</a></dd>
                @endif
            </dl>
        </x-card>
        @if ($opens !== [])
            <x-card title="Access" id="eventGlanceAccessTitle" part="eventGlanceAccess" testid="glanceAccess" :level="2">
                <p class="mb-0" data-testid="glanceAccessLine">@if ($accessChoices !== null)<a href="#eventAccessSection">{{ implode(', ', $opens) }}</a>@else{{ implode(', ', $opens) }}@endif, from {{ $access->startsBeforeSeconds === 0 ? 'the start' : $minutes($access->startsBeforeSeconds).' before' }} to {{ $access->endsAfterSeconds === 0 ? 'the end' : $minutes($access->endsAfterSeconds).' after' }} of each meeting</p>
            </x-card>
        @else
            <div id="eventGlanceAccess" data-mh-part hidden></div>
        @endif
    </x-slot:lead>
</x-record-aside>
