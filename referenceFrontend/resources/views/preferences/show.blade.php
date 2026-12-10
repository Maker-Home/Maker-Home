{{--
    Preferences (App\Http\Controllers\Preferences\ShowPreferences, docs/design.md section 5.4): every choice
    the signed-in person makes for themselves about this site, in groups, each a heading over its rows, a
    line between them. Appearance holds the theme (<x-feature::preferences.theme-choice>); Advanced holds the development bar
    (<x-feature::preferences.dev-bar-choice>). The account menu's entry opens it in the modal; with script off it is a page of its
    own. Each choice is a form of its own that acts as it is pressed, so it is the read-only form of a form's
    own page (<x-modal-page read-only>): no Save, and Close, a link back to $back, the page it was opened
    from. Classes: .mh-preferences and its parts (public/assets/app.css).
--}}
@use('App\Http\Controllers\Preferences\ShowPreferences')
<x-layouts.portal :title="ShowPreferences::TITLE" width="reading">
    <x-modal-page read-only class="mh-preferences" :title="ShowPreferences::TITLE" id="preferences" testid="preferences" :back="$back">
        <x-slot:line>Your own choices for this site.</x-slot:line>
        <section class="mh-preferences__group" aria-labelledby="preferencesAppearance" data-testid="preferencesAppearance">
            <h2 class="mh-preferences__heading" id="preferencesAppearance">Appearance</h2>
            <x-feature::preferences.theme-choice />
        </section>
        <section class="mh-preferences__group" aria-labelledby="preferencesAdvanced" data-testid="preferencesAdvanced">
            <h2 class="mh-preferences__heading" id="preferencesAdvanced">Advanced</h2>
            <x-feature::preferences.dev-bar-choice />
        </section>
    </x-modal-page>
</x-layouts.portal>
