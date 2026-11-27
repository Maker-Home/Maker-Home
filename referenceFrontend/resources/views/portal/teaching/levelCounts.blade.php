{{--
    How many people of each pricing level the roster holds, above it, so that an instructor knows what to
    prepare (docs/design.md EVT-43): "Regular 6 · VIP 2", drawn only where the event offers several levels.
    $event is the event as readEvent answered it; $lines the roster (App\Support\Events\RosterLine).
--}}
@php
    $levelCounts = ($event->severalPricingLevels ?? false) ? \App\Support\Events\RosterLine::levelCounts($lines) : [];
@endphp
@if ($levelCounts !== [])
    <p class="text-secondary mb-2" data-testid="rosterLevelCounts">
        @foreach ($levelCounts as $levelCount)
            <span data-testid="rosterLevelCount">{{ $levelCount['name'] }} {{ $levelCount['count'] }}</span>@if (! $loop->last) · @endif
        @endforeach
    </p>
@endif
