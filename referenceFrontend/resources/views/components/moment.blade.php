{{--
    A moment as every page shows it: in the organization's time zone, with the zone named
    (App\Services\Admin\OrganizationTime, the one helper for moments), inside a time element that carries
    it in UTC for a machine. A moment that is not there shows a dash.
--}}
@props(['at' => null])
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@if ($at instanceof \DateTimeInterface)
    <time datetime="{{ \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}">{{ $organizationTime->show($at) }}</time>
@else
    <span class="text-secondary">—</span>
@endif
