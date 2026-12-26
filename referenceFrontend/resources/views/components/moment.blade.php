{{--
    A moment as every page shows it: in the organization's time zone, with the zone named
    (App\Services\Admin\OrganizationTime, the one helper for moments), inside a time element that carries
    it in UTC for a machine. `day` draws only the moment's day in that zone, as a record's day reads ("4 Nov
    2026"), with the full moment as its hover text. A moment that is not there shows a dash. It is drawn on one
    line with nothing after it, so a sentence it ends closes on its full stop with no space before it.
--}}
@props(['at' => null, 'day' => false])
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@if ($at instanceof \DateTimeInterface)<time datetime="{{ \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}"@if ($day) title="{{ $organizationTime->show($at) }}"@endif>{{ $day ? $organizationTime->showDay($at) : $organizationTime->show($at) }}</time>@else<span class="text-secondary">—</span>@endif
