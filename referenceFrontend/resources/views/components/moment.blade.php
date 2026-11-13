{{--
    A moment as an admin screen shows it: in the organization's time zone, with the zone named, inside a
    time element that carries it in UTC for a machine. A moment that is not there shows a dash.
--}}
@props(['at', 'zone'])
@if ($at === null)
    <span class="text-secondary">—</span>
@else
    <time datetime="{{ $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}">{{ $at->setTimezone($zone)->format('Y-m-d H:i:s T') }}</time>
@endif
