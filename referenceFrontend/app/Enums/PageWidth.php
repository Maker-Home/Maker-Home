<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How wide a page is drawn, the one word a page gives its layout and never a measurement. A page that
 * shows many things (a home, a list, a detail page, the calendar) uses the whole width; a page that is
 * read or filled in (a form, a page of text, signing in, an error) holds one column a reader's eye can
 * follow. The stylesheet holds the measurements (public/assets/app.css, the width rule).
 */
enum PageWidth: string
{
    case Full = 'full';
    case Reading = 'reading';

    /**
     * The classes the page's own block carries.
     */
    public function classes(): string
    {
        return match ($this) {
            self::Full => 'mh-page',
            self::Reading => 'mh-page mh-page--reading',
        };
    }
}
