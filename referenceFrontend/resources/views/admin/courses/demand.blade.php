{{--
    A course's demand, on its page (App\Http\Controllers\Admin\Courses\ShowCourse, EVT-20, REP-10), as
    readCourse answers it ($demand): the numbers Class demand shows in the kit's facts, Last taught from the
    course's last class ($lastClass), "Certifications
    expiring" among them only while the setting that counts them is on ($expiring, ExpiringDemand), and its
    status. The fact Interested leads to the people interested in the course where the page gives its
    address ($requestsLink), and under the facts its open offers to teach are counted, leading to the
    Offers tab of Class demand narrowed to the course where the page gives that address ($offersLink);
    each is null where the person may not open it, and the number is then plain words.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
@use('App\Http\Controllers\Admin\ClassDemand\ExpiringDemand')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $status = ClassDemandWords::status($demand);
    $counted = static fn (int $count, string $one, string $many): string => $count.' '.($count === 1 ? $one : $many);
@endphp
<x-card title="Demand" id="demandTitle" testid="courseDemand" class="mt-3">
    <x-facts testid="demandFacts">
        @if ($requestsLink !== null)
            <div class="mh-fact">
                <dt class="mh-fact__label">Interested</dt>
                <dd class="mh-fact__value" data-testid="demandRequests"><a href="{{ $requestsLink }}">{{ $demand->requestCount }}</a></dd>
            </div>
        @else
            <x-facts.fact label="Interested" :value="(string) $demand->requestCount" />
        @endif
        @if ($expiring)
            <x-facts.fact :label="ExpiringDemand::LABEL" :value="(string) $demand->expiringCount" />
        @endif
        <x-facts.fact label="Waitlist" :value="(string) $demand->waitlistCount" />
        <x-facts.fact label="Recent classes" :value="ClassDemandWords::recent($demand)" />
        <x-facts.fact label="Last taught" :value="$organization->show($lastClass?->startsAt)" />
        <x-facts.fact label="Status" :value="$status === [] ? 'None' : implode(', ', $status)" :attention="$status !== []" />
    </x-facts>
    <ul class="list-inline mb-0 mt-3">
        <li class="list-inline-item" data-testid="demandOffers">
            @if ($offersLink !== null)
                <a href="{{ $offersLink }}">{{ $counted($demand->openOfferCount, 'open offer to teach', 'open offers to teach') }}</a>
            @else
                {{ $counted($demand->openOfferCount, 'open offer to teach', 'open offers to teach') }}
            @endif
        </li>
    </ul>
</x-card>
