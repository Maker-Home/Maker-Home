{{--
    The At a glance column of a course's page (D317, <x-record-aside>), read from the course the page reads and
    the upcoming classes it reads ($classes), and nothing else. Both cards stand in its `lead`, so on a phone
    they stand above the open section. The status card: Deleted where the course is retired, Scheduled while
    a class of it is coming, and otherwise Not scheduled (<x-status>); its next class's day in the kit's big
    line (.mh-record-aside__figure), or "No class scheduled"; and under it its last class's day and how many
    classes are coming, each where the read gives it. The Summary: Coming classes, how many, where the page
    read them; Instructors, how many, in the warning tone at one or none as the list of courses marks it;
    Demand, how many people want it, where the read gives it; each a link to the Classes and instructors tab;
    Grants and Requires, each a link to the Details tab, the certifications by name or "Nothing", each
    where the caller may list the certifications, as the fields show them; Seats, of each class, or its levels' joined, or "No limit", Price, the lowest, and the terms a new class
    starts with, Registration closes, Full refund until and Cancellation fee after deadline, the fee's percent, in the public page's words
    (TermsWords) or "The organization's setting", each a link to the Prices and seats tab; and Documents, how many it carries, a link to the Roster and documents tab. Each card is a
    part of the page (courseGlance, courseGlanceSummary); Save, Discard and Delete redraw them with the body
    they stand in (ShowCourse::WHOLE), and a press on an instructor by name (ShowCourse::INSTRUCTORS).
--}}
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Http\Controllers\Public\Events\TermsWords')
@use('App\Support\Admin\Events\EventWords')
@inject('glanceTime', 'App\Services\Admin\OrganizationTime')
@inject('glanceClock', 'Psr\Clock\ClockInterface')
@inject('glancePerson', 'App\Services\Admin\CurrentPerson')
@php
    $zone = $glanceTime->zone();
    $coming = is_array($classes) ? count($classes) : null;
    $names = static fn (array $references): string => $references === [] ? 'Nothing' : implode(', ', array_map(static fn (object $reference): string => $reference->name, $references));
    $price = EventWords::lowestPrice($course->pricingLevels);
    $documentCount = count($course->documents);
    $seesCertifications = $glancePerson->mayCall('listCertifications');
    $under = array_filter([
        $course->lastClass?->startsAt !== null ? 'Last class '.EventWords::glanceDay($course->lastClass->startsAt, $zone, $glanceClock->now()) : null,
        $coming !== null ? $coming.' coming' : null,
    ]);
@endphp
<x-record-aside>
    <x-slot:lead>
        <x-card title="Status" id="courseGlanceTitle" part="courseGlance" testid="glanceLead" :level="2">
            @if ($course->retiredAt !== null)
                <x-status data-testid="glanceStatus">Deleted</x-status>
            @elseif ($course->nextClass !== null)
                <x-status tone="success" data-testid="glanceStatus">Scheduled</x-status>
            @else
                <x-status tone="warning" data-testid="glanceStatus">Not scheduled</x-status>
            @endif
            <p class="mh-record-aside__figure" data-testid="glanceFigure">{{ $course->nextClass?->startsAt !== null ? 'Next class '.EventWords::glanceDay($course->nextClass->startsAt, $zone, $glanceClock->now()) : 'No class scheduled' }}</p>
            @if ($under !== [])
                <p class="text-secondary mb-0" data-testid="glanceUnder">{{ implode(' · ', $under) }}</p>
            @endif
        </x-card>
        <x-card title="Summary" id="courseGlanceSummaryTitle" part="courseGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                @if ($coming !== null)
                    <dt>Coming classes</dt><dd data-testid="glanceComing"><a href="#courseClasses">{{ $coming === 0 ? 'None' : $coming }}</a></dd>
                @endif
                @if ($course->instructorCount !== null)
                    <dt>Instructors</dt>
                    <dd data-testid="glanceInstructors"><a href="#courseClasses">@if (CourseWords::fewInstructors($course->instructorCount))<x-status tone="warning" title="One instructor or none">{{ $course->instructorCount }}</x-status>@else{{ $course->instructorCount }}@endif</a></dd>
                @endif
                @if ($course->demand !== null)
                    <dt>Demand</dt><dd data-testid="glanceDemand"><a href="#courseClasses">{{ $course->demand->total === 0 ? 'Nobody waiting' : $course->demand->total.' waiting' }}</a></dd>
                @endif
                @if ($seesCertifications)
                    <dt>Grants</dt><dd data-testid="glanceGrants"><a href="#courseDetails">{{ $names($course->grantedCertifications) }}</a></dd>
                    <dt>Requires</dt><dd data-testid="glanceRequires"><a href="#courseDetails">{{ $names($course->requiredCertifications) }}</a></dd>
                @endif
                <dt>Seats</dt><dd data-testid="glanceSeats"><a href="#coursePrices">{{ $course->seats === null ? CourseWords::seats(null, $course->pricingLevels) : $course->seats.' a class' }}</a></dd>
                <dt>Price</dt><dd data-testid="glancePrice"><a href="#coursePrices">{{ $price ?? 'None set' }}</a></dd>
                <dt>Registration closes</dt><dd data-testid="glanceCloses"><a href="#coursePrices">{{ TermsWords::stated($course->registrationClosesHoursBefore, TermsWords::hoursBefore(...)) }}</a></dd>
                <dt>Full refund until</dt><dd data-testid="glanceFullRefund"><a href="#coursePrices">{{ TermsWords::stated($course->cancelHoursBefore, TermsWords::hoursBefore(...)) }}</a></dd>
                <dt>Cancellation fee after deadline</dt><dd data-testid="glanceFeeAfter"><a href="#coursePrices">{{ TermsWords::stated($course->cancellationFeePercent, TermsWords::feeAfter(...)) }}</a></dd>
                <dt>Documents</dt><dd class="mb-0" data-testid="glanceDocuments"><a href="#courseRoster">{{ $documentCount === 0 ? 'None' : $documentCount }}</a></dd>
            </dl>
        </x-card>
    </x-slot:lead>
</x-record-aside>
