{{--
    A setting's value as the settings screens show it: a secret only as set or not, and any other value
    as admin/settings/plainValue.blade.php shows it.
--}}
@if ($setting->secret)
    <span class="badge bg-secondary-lt" data-testid="secretValue">{{ $setting->isSet ? 'Secret, set' : 'Secret, not set' }}</span>
@else
    @include('admin.settings.plainValue', ['value' => $setting->value])
@endif
