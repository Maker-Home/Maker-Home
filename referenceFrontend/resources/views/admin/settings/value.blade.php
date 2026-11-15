{{--
    A setting's value as the settings screens show it: a hidden value only as set or not, and any other
    as admin/settings/plainValue.blade.php shows it, in words and with its unit.
--}}
@if ($setting->secret)
    <span class="badge bg-secondary-lt" data-testid="secretValue">{{ $setting->isSet ? 'Hidden value, set' : 'Hidden value, not set' }}</span>
@else
    @include('admin.settings.plainValue', ['value' => $setting->value, 'key' => $setting->key])
@endif
