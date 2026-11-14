{{--
    A setting's declared default (docs/design.md R133), which it reads with no value stored and goes back to
    when it is put back to its default. The API gives none for a setting declared a secret, and the page
    says so rather than show a dash that reads as an empty default.
--}}
@if ($setting->secret && $setting->default === null)
    <span class="text-secondary">Not shown: a secret's default is never given</span>
@else
    @include('admin.settings.plainValue', ['value' => $setting->default])
@endif
