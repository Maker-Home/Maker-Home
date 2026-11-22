<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The site's theme a person chooses (docs/design.md section 5.4): the kit's light theme, its dark theme,
 * or Auto, which follows the browser's own setting (`prefers-color-scheme`). Dark is the start, for anyone
 * who has never chosen. The value is what the theme's cookie and the frontend's app data for the person
 * hold (App\Services\Theme\ThemeChoice), and what the page shell writes on the root element as
 * data-mh-theme for public/assets/theme.js.
 */
enum Theme: string
{
    case Light = 'light';
    case Dark = 'dark';
    case Auto = 'auto';

    /** The theme of a person who has never chosen. */
    public const self START = self::Dark;

    /**
     * The theme a kept value names.
     *
     * @param  ?string  $value  What a cookie or the app data holds, null where it holds nothing that is text.
     * @return ?self Null where it names none of the three, which counts as no choice.
     */
    public static function fromKept(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }

    /**
     * The word a person reads for it.
     */
    public function label(): string
    {
        return match ($this) {
            self::Light => 'Light',
            self::Dark => 'Dark',
            self::Auto => 'Auto',
        };
    }

    /**
     * The kit's theme the server draws on the root element (data-bs-theme). Auto is drawn dark, the start,
     * and the page's script sets the browser's own at once, before the page is painted; with script off it
     * stays dark.
     */
    public function drawn(): string
    {
        return $this === self::Light ? self::Light->value : self::Dark->value;
    }
}
