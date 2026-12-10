{{--
    The site's theme, chosen by the signed-in person (docs/design.md section 5.4): a row of Preferences'
    Appearance (preferences/show.blade.php), "Theme", then Light, Dark and Auto, three buttons of one form,
    the present choice pressed (aria-pressed), or Dark for one who has never chosen
    (App\Services\Theme\ThemeChoice). A page for nobody signed in is light and offers no control.

    The form posts the button's word to `theme.choose` (App\Http\Controllers\Theme\ChooseTheme), which
    keeps it and comes back to the page it was sent from, so it works with script off. The page writes
    nothing of its own address into the form. With script, public/assets/theme.js shows the page in the
    theme at once and sends the same form in the background, so the page is not loaded again, inside the
    modal as on a page of its own. That script takes the form by its mark, data-mh-theme-form, ahead of
    every other script, so the form is marked a page (data-mh-page) for public/assets/parts.js, which never
    sends it. Classes: .mh-preference and its parts (public/assets/app.css).
--}}
@inject('themeChoice', 'App\Services\Theme\ThemeChoice')
@php
    $shown = $themeChoice->shown();
@endphp
<form method="post" action="{{ route('theme.choose') }}" {{ $attributes->class(['mh-preference']) }} data-mh-theme-form data-mh-page data-testid="themeChoice">
    @csrf
    <span class="mh-preference__name" aria-hidden="true"><span class="mh-preference__label">Theme</span></span>
    <div class="mh-preference__choices" role="group" aria-label="Theme">
        @foreach (\App\Enums\Theme::cases() as $theme)
            <x-button variant="link" class="mh-preference__choice" :name="\App\Http\Controllers\Theme\ChooseTheme::THEME_FIELD" :value="$theme->value" :aria-pressed="$theme === $shown ? 'true' : 'false'" data-mh-theme-choice :testid="'theme-'.$theme->value">{{ $theme->label() }}</x-button>
        @endforeach
    </div>
</form>
