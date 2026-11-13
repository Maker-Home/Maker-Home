{{--
    A setting's value as the settings screens show it: a secret only as set or not, a value that is not
    there as a dash, a yes or no as true or false, and anything else as its JSON. Every part is escaped.
--}}
@if ($setting->secret)
    <span class="badge bg-secondary-lt" data-testid="secretValue">{{ $setting->isSet ? 'Secret, set' : 'Secret, not set' }}</span>
@elseif ($setting->value === null)
    <span class="text-secondary">—</span>
@elseif (is_string($setting->value))
    <span>{{ $setting->value }}</span>
@else
    <code>{{ json_encode($setting->value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) }}</code>
@endif
