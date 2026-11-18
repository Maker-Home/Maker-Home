{{--
    A course's demand, on its page (App\Http\Controllers\Admin\Courses\ShowCourse, EVT-20, REP-10), as
    readCourse answers it ($demand): the numbers Class demand shows in the kit's facts, its status, and
    its open requests and open offers to teach counted, each leading to its tab of Class demand narrowed
    to the course, where the person may open that tab ($mayOpenRequests, $mayOpenOffers).
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $status = ClassDemandWords::status($demand);
    $counted = static fn (int $count, string $one, string $many): string => $count.' '.($count === 1 ? $one : $many);
@endphp
<x-card title="Demand" id="demandTitle" testid="courseDemand" class="mt-3">
    <x-facts testid="demandFacts">
        <x-facts.fact label="Requests" :value="(string) $demand->requestCount" />
        <x-facts.fact label="Expiring" :value="(string) $demand->expiringCount" />
        <x-facts.fact label="Waitlist" :value="(string) $demand->waitlistCount" />
        <x-facts.fact label="Recent classes" :value="ClassDemandWords::recent($demand)" />
        <x-facts.fact label="Last taught" :value="$organization->show($demand->lastTaughtAt)" />
        <x-facts.fact label="Status" :value="$status === [] ? 'None' : implode(', ', $status)" :attention="$status !== []" />
    </x-facts>
    <ul class="list-inline mb-0 mt-3">
        <li class="list-inline-item" data-testid="demandRequests">
            @if ($mayOpenRequests)
                <a href="{{ route('admin.classDemand.requests', ['courseId' => $course->id]) }}">{{ $counted($demand->requestCount, 'open request', 'open requests') }}</a>
            @else
                {{ $counted($demand->requestCount, 'open request', 'open requests') }}
            @endif
        </li>
        <li class="list-inline-item" data-testid="demandOffers">
            @if ($mayOpenOffers)
                <a href="{{ route('admin.classDemand.offers', ['courseId' => $course->id]) }}">{{ $counted($demand->openOfferCount, 'open offer to teach', 'open offers to teach') }}</a>
            @else
                {{ $counted($demand->openOfferCount, 'open offer to teach', 'open offers to teach') }}
            @endif
        </li>
    </ul>
</x-card>
