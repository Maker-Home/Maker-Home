{{--
    The theme's menu in the header for a visitor, who has no account menu to hold it (docs/design.md
    section 5.4): "Theme", which drops down the choice (<x-theme-choice>). It is a <details> element, so it
    opens with script off; assets/menu.js closes it on Escape or a press elsewhere, as the account menu.
--}}
<details {{ $attributes->class(['mh-theme-menu']) }} data-testid="themeMenu">
    <summary class="btn btn-ghost-secondary">Theme</summary>
    <div class="mh-theme-menu__list">
        <x-theme-choice />
    </div>
</details>
