{{--
    How many people of each pricing level the roster holds, above it, so that an instructor knows what to
    prepare (docs/design.md EVT-43): "Regular 6 · VIP 2", drawn only where the session offers several levels.
    $session is the session as readSession answered it; $lines the roster (App\Support\Sessions\RosterLine);
    $class, where given, the line's classes, as the teaching card's summary draws it.
--}}
@php
    $levelCounts = ($session->severalPricingLevels ?? false) ? \App\Support\Sessions\RosterLine::levelCounts($lines) : [];
@endphp
@if ($levelCounts !== [])
    <p class="{{ $class ?? 'text-secondary mb-2' }}" data-testid="rosterLevelCounts">
        @foreach ($levelCounts as $levelCount)
            <span data-testid="rosterLevelCount">{{ $levelCount['name'] }} {{ $levelCount['count'] }}</span>@if (! $loop->last) · @endif
        @endforeach
    </p>
@endif
