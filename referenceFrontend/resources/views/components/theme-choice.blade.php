{{--
    The site's theme, chosen by the signed-in person (docs/design.md section 5.4): "Theme", then Light,
    Dark and Auto, three buttons of one form, the present choice pressed (aria-pressed), or Dark for one
    who has never chosen (App\Services\Theme\ThemeChoice). It stands in the account menu
    (<x-account-menu>) and nowhere else: a page for nobody signed in is light and offers no control.

    The form posts the button's word to `theme.choose` (App\Http\Controllers\Theme\ChooseTheme), which
    keeps it and comes back to the page it was sent from, so it works with script off. The page writes
    nothing of its own address into the form. With script, public/assets/theme.js shows the page in the theme at once and sends the
    same form in the background, so the page is not loaded again. That script takes the form by its mark,
    data-mh-theme-form, ahead of every other script, so the form is marked a page (data-mh-page) for
    public/assets/parts.js, which never sends it.
--}}
@inject('themeChoice', 'App\Services\Theme\ThemeChoice')
@php
    $shown = $themeChoice->shown();
@endphp
<form method="post" action="{{ route('theme.choose') }}" {{ $attributes->class(['mh-theme']) }} data-mh-theme-form data-mh-page data-testid="themeChoice">
    @csrf
    <span class="mh-theme__label" aria-hidden="true">Theme</span>
    <div class="mh-theme__choices" role="group" aria-label="Theme">
        @foreach (\App\Enums\Theme::cases() as $theme)
            <button type="submit" class="mh-theme__choice" name="{{ \App\Http\Controllers\Theme\ChooseTheme::THEME_FIELD }}" value="{{ $theme->value }}" aria-pressed="{{ $theme === $shown ? 'true' : 'false' }}" data-mh-theme-choice data-testid="theme-{{ $theme->value }}">{{ $theme->label() }}</button>
        @endforeach
    </div>
</form>
