{{-- A moment the API gave, in UTC as the API keeps it, or a dash for none. --}}
@props(['at' => null])
@if ($at instanceof \DateTimeInterface)
    <time datetime="{{ $at->format(\DateTimeInterface::ATOM) }}">{{ $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i') }} UTC</time>
@else
    <span class="text-secondary">None</span>
@endif
