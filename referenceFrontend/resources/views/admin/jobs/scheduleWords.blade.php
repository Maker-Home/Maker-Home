{{--
    When a task runs, in words ($schedule, the API's Schedule or the text it sent for a built-in task's
    own frequency; $runAt, the time of a task that runs once; $zone, the organization's time zone). The
    fixed times the scheduler keeps in UTC are shown as the organization's own time, with no zone.
--}}
@php
    $scheduleValue = $schedule instanceof \BackedEnum ? (string) $schedule->value : $schedule;
    $local = static fn (string $utc, string $format): string => (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($zone)->format($format);
    $scheduleText = match ($scheduleValue) {
        'minutely' => 'Every minute',
        '10minutely' => 'Every ten minutes',
        'hourly' => 'Every hour',
        'daily' => 'Every day at midnight',
        'midnight' => 'Every day at '.$local('today 00:00', 'g:i a'),
        'morning' => 'Every day at '.$local('today 08:00', 'g:i a'),
        'weekly' => 'Every week, on '.$local('sunday 00:00', 'l').' at '.$local('sunday 00:00', 'g:i a'),
        'once' => 'Once',
        default => \App\Support\Admin\Words::of($scheduleValue),
    };
@endphp
{{ $scheduleText }}
@if (isset($runAt) && $runAt !== null)
    <div class="small"><x-moment :at="$runAt" /></div>
@endif
