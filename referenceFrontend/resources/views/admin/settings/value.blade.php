{{--
    A setting's value as the settings screens show it: a hidden value only as set or not, a value that is
    an id with a name the person can be shown as that name ($shownAs, App\Services\Admin\SettingReferences,
    where it is given), and any other as admin/settings/plainValue.blade.php shows it, in words and with its
    unit.
--}}
@if ($setting->secret)
    <x-status tone="neutral" data-testid="secretValue">{{ $setting->isSet ? 'Secret, set' : 'Secret, not set' }}</x-status>
@elseif (isset($shownAs) && is_string($shownAs))
    <span data-testid="settingNamed">{{ $shownAs }}</span>
@else
    @include('admin.settings.plainValue', ['value' => $setting->value, 'key' => $setting->key])
@endif
