{{--
    A value that is not hidden, as the settings screens show it, in words: nothing as "Not set", empty
    text as "Empty", text as it is, a yes or no as On or Off, a list of plain values one to a line, and
    any other structured value as its JSON. A whole number is shown with the unit the setting's key ends
    in ($key, where it is given): seconds, minutes, hours, days or bytes, or a count a minute, an hour or
    a day. Where it is a round number of a larger unit, that comes first and the number as stored follows
    it: "10 minutes (600 seconds)". Every part is escaped.
--}}
@php
    $unitKey = isset($key) && is_string($key) ? \Illuminate\Support\Str::afterLast($key, '.') : '';
    $shown = null;
    if (is_int($value)) {
        $counted = static fn (int $count, string $unit): string => \App\Support\Admin\SystemWords::number($count).' '.$unit.(abs($count) === 1 ? '' : 's');
        $steps = match (true) {
            str_ends_with($unitKey, 'Seconds') => ['second', [[86400, 'day'], [3600, 'hour'], [60, 'minute']]],
            str_ends_with($unitKey, 'Minutes') => ['minute', [[1440, 'day'], [60, 'hour']]],
            str_ends_with($unitKey, 'Hours') => ['hour', [[24, 'day']]],
            str_ends_with($unitKey, 'Days') => ['day', []],
            str_ends_with($unitKey, 'Bytes') => ['byte', [[1073741824, 'GB'], [1048576, 'MB'], [1024, 'KB']]],
            default => null,
        };
        $rate = match (true) {
            str_ends_with($unitKey, 'PerMinute') => ' a minute',
            str_ends_with($unitKey, 'PerHour') => ' an hour',
            str_ends_with($unitKey, 'PerDay') => ' a day',
            default => '',
        };
        if ($steps === null) {
            $shown = \App\Support\Admin\SystemWords::number($value).$rate;
        } else {
            $shown = $counted($value, $steps[0]);
            foreach ($steps[1] as [$size, $larger]) {
                if ($value !== 0 && $value % $size === 0) {
                    $whole = intdiv($value, $size);
                    $shown = ($steps[0] === 'byte' ? \App\Support\Admin\SystemWords::number($whole).' '.$larger : $counted($whole, $larger)).' ('.$shown.')';
                    break;
                }
            }
        }
    }
@endphp
@if ($value === null)
    <span class="text-secondary">Not set</span>
@elseif ($value === '')
    <span class="text-secondary">Empty</span>
@elseif (is_string($value))
    <span>{{ $value }}</span>
@elseif (is_bool($value))
    <span>{{ $value ? 'On' : 'Off' }}</span>
@elseif (is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, static fn (mixed $item): bool => ! is_scalar($item)) === [])
    <ul class="list-unstyled mb-0">
        @foreach ($value as $item)
            <li>{{ is_bool($item) ? ($item ? 'On' : 'Off') : $item }}</li>
        @endforeach
    </ul>
@elseif ($shown !== null)
    <span>{{ $shown }}</span>
@else
    <code>{{ json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) }}</code>
@endif
