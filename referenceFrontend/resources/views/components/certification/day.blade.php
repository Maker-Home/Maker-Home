{{--
    A day of a certification's card (<x-certification>), as the API writes a day (`on`, 2030-01-31):
    shown in words, "31 January 2030", inside a time element that carries the day for a machine. A day
    the card cannot read is shown as it came.
--}}
@props(['on'])
@php
    $read = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $on);
    $readable = $read instanceof \DateTimeImmutable && $read->format('Y-m-d') === $on;
@endphp
@if ($readable)<time datetime="{{ $on }}">{{ $read->format('j F Y') }}</time>@else{{ $on }}@endif
