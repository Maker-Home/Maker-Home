{{--
    The At a glance column of a program's page (D317, <x-record-aside>), read from the program the page reads and
    the coming sessions it reads ($classes), and nothing else. Both cards stand in its `lead`, so on a phone
    they stand above the open section. The status card: Deleted where the program is retired, Scheduled while
    a session of it is coming, and otherwise Not scheduled (<x-status>); its next session's day in the kit's big
    line (.mh-record-aside__figure), or "No session scheduled"; and under it its last session's day and how many
    sessions are coming, each where the read gives it. The Summary: its Type, Class or Event; Coming sessions, how many, where the page
    read them; Instructors, how many, in the warning tone at one or none as the list of programs marks it;
    Demand, how many people want it, where the read gives it; each a link to the Sessions tab;
    Grants and Requires, each a link to the Details tab, the certifications by name or "Nothing", each
    where the caller may list the certifications, as the fields show them; the four facts of a class alone
    are drawn where the read gives them, so an Event program draws none; Registration, how a person comes; Seats, of each session, or its levels' joined, or "No limit", Price, the lowest, and the terms a new session
    starts with, Registration closes, Full refund until and Cancellation fee after deadline, the fee's percent, in the public page's words
    (TermsWords) or "The organization's setting", each a link to the Prices and seats tab; and Documents, how many it carries, a link to the Documents and store items tab. Each card is a
    part of the page (programGlance, programGlanceSummary); Save, Discard and Delete redraw them with the body
    they stand in (ShowProgram::WHOLE), and a press on an instructor by name (ShowProgram::INSTRUCTORS).
--}}
@use('App\Http\Controllers\Admin\Programs\ProgramWords')
@use('App\Http\Controllers\Public\Sessions\TermsWords')
@use('App\Support\Admin\Sessions\SessionWords')
@inject('glanceTime', 'App\Services\Admin\OrganizationTime')
@inject('glanceClock', 'Psr\Clock\ClockInterface')
@inject('glancePerson', 'App\Services\Admin\CurrentPerson')
@php
    $zone = $glanceTime->zone();
    $coming = is_array($classes) ? count($classes) : null;
    $names = static fn (array $references): string => $references === [] ? 'Nothing' : implode(', ', array_map(static fn (object $reference): string => $reference->name, $references));
    $price = SessionWords::lowestPrice($program->pricingLevels);
    $documentCount = count($program->documents);
    $seesCertifications = $glancePerson->mayCall('listCertifications');
    $under = array_filter([
        $program->lastSession?->startsAt !== null ? 'Last session '.SessionWords::glanceDay($program->lastSession->startsAt, $zone, $glanceClock->now()) : null,
        $coming !== null ? $coming.' coming' : null,
    ]);
@endphp
<x-record-aside>
    <x-slot:lead>
        <x-card title="Status" id="programGlanceTitle" part="programGlance" testid="glanceLead" :level="2">
            @if ($program->retiredAt !== null)
                <x-status data-testid="glanceStatus">Deleted</x-status>
            @elseif ($program->nextSession !== null)
                <x-status tone="success" data-testid="glanceStatus">Scheduled</x-status>
            @else
                <x-status tone="warning" data-testid="glanceStatus">Not scheduled</x-status>
            @endif
            <p class="mh-record-aside__figure" data-testid="glanceFigure">{{ $program->nextSession?->startsAt !== null ? 'Next session '.SessionWords::glanceDay($program->nextSession->startsAt, $zone, $glanceClock->now()) : 'No session scheduled' }}</p>
            @if ($under !== [])
                <p class="text-secondary mb-0" data-testid="glanceUnder">{{ implode(' · ', $under) }}</p>
            @endif
        </x-card>
        <x-card title="Summary" id="programGlanceSummaryTitle" part="programGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                <dt>Type</dt><dd data-testid="glanceType">{{ \App\Support\Admin\Programs\ProgramPickWords::type($program) }}</dd>
                @if ($coming !== null)
                    <dt>Coming sessions</dt><dd data-testid="glanceComing"><a href="#programSessions">{{ $coming === 0 ? 'None' : $coming }}</a></dd>
                @endif
                @if ($program->instructorCount !== null)
                    <dt>Instructors</dt>
                    <dd data-testid="glanceInstructors"><a href="#programSessions">@if (ProgramWords::fewInstructors($program->instructorCount))<x-status tone="warning" title="One instructor or none">{{ $program->instructorCount }}</x-status>@else{{ $program->instructorCount }}@endif</a></dd>
                @endif
                @if ($program->demand !== null)
                    <dt>Demand</dt><dd data-testid="glanceDemand"><a href="#programSessions">{{ $program->demand->total === 0 ? 'Nobody waiting' : $program->demand->total.' waiting' }}</a></dd>
                @endif
                @if ($seesCertifications && $program->grantedCertifications !== null && $program->requiredCertifications !== null)
                    <dt>Grants</dt><dd data-testid="glanceGrants"><a href="#programDetails">{{ $names($program->grantedCertifications) }}</a></dd>
                    <dt>Requires</dt><dd data-testid="glanceRequires"><a href="#programDetails">{{ $names($program->requiredCertifications) }}</a></dd>
                @endif
                <dt>Registration</dt><dd data-testid="glanceRegistration"><a href="#programPrices">{{ SessionWords::registration($program->registration) }}</a></dd>
                <dt>Seats</dt><dd data-testid="glanceSeats"><a href="#programPrices">{{ $program->seats === null ? ProgramWords::seats(null, $program->pricingLevels) : $program->seats.' a session' }}</a></dd>
                <dt>Price</dt><dd data-testid="glancePrice"><a href="#programPrices">{{ $price ?? 'None set' }}</a></dd>
                <dt>Registration closes</dt><dd data-testid="glanceCloses"><a href="#programPrices">{{ TermsWords::stated($program->registrationClosesHoursBefore, TermsWords::hoursBefore(...)) }}</a></dd>
                <dt>Full refund until</dt><dd data-testid="glanceFullRefund"><a href="#programPrices">{{ TermsWords::stated($program->cancelHoursBefore, TermsWords::hoursBefore(...)) }}</a></dd>
                <dt>Cancellation fee after deadline</dt><dd data-testid="glanceFeeAfter"><a href="#programPrices">{{ TermsWords::stated($program->cancellationFeePercent, TermsWords::feeAfter(...)) }}</a></dd>
                <dt>Documents</dt><dd class="mb-0" data-testid="glanceDocuments"><a href="#programDocumentsAndItems">{{ $documentCount === 0 ? 'None' : $documentCount }}</a></dd>
            </dl>
        </x-card>
    </x-slot:lead>
</x-record-aside>
