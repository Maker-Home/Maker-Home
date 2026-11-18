{{--
    The card "Teaching" on the member's home (App\Providers\PortalTeachingServiceProvider, POR-12), above
    "Yours", for a person who teaches a class that counts now: the class on today, or else the next, with
    its time and place, how many are registered and checked in, and "Open the roster". It reads it itself,
    in one call made only for such a person (App\Services\Portal\TeachingClasses::next()), shows the
    server's refusal in its place, and draws nothing where nothing is to come.
--}}
@inject('teachingPerson', 'App\Services\Portal\PortalPerson')
@php
    $teachingNext = \App\Services\Portal\TeachingClasses::teaches($teachingPerson) ? app(\App\Services\Portal\TeachingClasses::class)->next() : null;
@endphp
@if ($teachingNext !== null)
    <x-card plain title="Teaching" id="teachingCardTitle" level="2" testid="teachingCard">
        @if ($teachingNext instanceof \App\Support\Api\ShownRefusal)
            <x-refusal :refusal="$teachingNext" />
        @else
            <p class="mb-0 fw-bold" data-testid="teachingNext">{{ $teachingNext->title }}</p>
            <p class="mb-0 text-secondary">{{ $teachingNext->whenAndWhere() }}</p>
            @if ($teachingNext->counts !== null)
                <p class="mb-0" data-testid="teachingNextCounts">{{ $teachingNext->counts }}</p>
            @endif
        @endif
        @if ($teachingNext instanceof \App\Support\Portal\TaughtClass)
            <x-slot:actions>
                <a class="btn btn-sm mh-btn--soft" href="{{ $teachingNext->href }}" data-testid="teachingOpen">Open the roster</a>
            </x-slot:actions>
        @endif
    </x-card>
@endif
