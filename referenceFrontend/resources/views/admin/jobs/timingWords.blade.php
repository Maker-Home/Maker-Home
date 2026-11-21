{{--
    When a built-in task runs, in words ($timing, the API's ScheduledJobTiming, or null where the API
    gives none; $zone, the organization's time zone). The time is the one the task is declared at, in
    its own zone, and that zone is named where it is not the organization's.
--}}
@php
    $frequency = $timing === null ? null : ($timing->frequency instanceof \BackedEnum ? (string) $timing->frequency->value : $timing->frequency);
    $declared = $timing?->time === null ? false : \DateTimeImmutable::createFromFormat('!H:i', $timing->time);
    $at = $declared === false ? (string) ($timing?->time ?? '') : $declared->format('g:i a');
    $day = $timing?->dayOfWeek === null ? '' : (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][$timing->dayOfWeek] ?? '');
    $timingText = match ($frequency) {
        'everyMinute' => 'Every minute',
        'everyTenMinutes' => 'Every ten minutes',
        'hourly' => 'Every hour',
        'daily' => 'Every day at '.$at,
        'weekly' => 'Every '.$day.' at '.$at,
        default => 'On its own schedule',
    };
    if ($at !== '' && in_array($frequency, ['daily', 'weekly'], true) && $timing->timeZone !== $zone->getName()) {
        $timingText .= ' ('.$timing->timeZone.')';
    }
@endphp
{{ $timingText }}
