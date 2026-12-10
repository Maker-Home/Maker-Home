{{--
    The theme's menu in the header for a visitor, who has no account menu to hold it (docs/design.md
    section 5.4): "Theme", the kit's dropdown button (<x-dropdown>), which drops down the choice
    (<x-feature::preferences.theme-choice>). It opens with script off; assets/menu.js closes it on Escape or a press elsewhere,
    as the account menu. A class given is added to its button's own.
--}}
<x-dropdown label="Theme" align="end" testid="themeMenu" {{ $attributes->class(['mh-theme-menu__toggle']) }}>
    <div class="mh-theme-menu">
        <x-feature::preferences.theme-choice />
    </div>
</x-dropdown>
