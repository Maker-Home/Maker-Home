{{--
    A setting's value as the settings screens show it (OPS-16): a hidden value only as set or not, a value
    that is an id with a name the person can be shown as that name ($shownAs, where it is given), and any
    other in words and with its unit.
--}}
@if ($setting->secret)
    <x-status tone="neutral" data-testid="secretValue">{{ $setting->hasValue ? 'Secret, set' : 'Secret, not set' }}</x-status>
@elseif (isset($shownAs) && is_string($shownAs))
    <span data-testid="settingNamed">{{ $shownAs }}</span>
@else
    @include('admin.settings.plainValue', ['value' => $setting->value, 'key' => $setting->key])
@endif
