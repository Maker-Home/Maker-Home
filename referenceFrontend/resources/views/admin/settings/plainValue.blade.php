{{--
    A value that is not a secret, as the settings screens show it: a value that is not there as a dash,
    text as it is, and anything else, a yes or no and a number among them, as its JSON. Every part is escaped.
--}}
@if ($value === null)
    <span class="text-secondary">—</span>
@elseif (is_string($value))
    <span>{{ $value }}</span>
@else
    <code>{{ json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) }}</code>
@endif
