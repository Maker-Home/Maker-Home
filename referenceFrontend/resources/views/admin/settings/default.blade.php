{{--
    A setting's default (docs/design.md R133), which it reads with no value saved and goes back to when it
    is put back to its default. The API gives none for a hidden setting, and the page says so rather than
    show a value that reads as an empty default.
--}}
@if ($setting->secret && $setting->default === null)
    <span class="text-secondary">Not shown</span>
@else
    @include('admin.settings.plainValue', ['value' => $setting->default, 'key' => $setting->key])
@endif
