<?php

declare(strict_types=1);

namespace App\Http\Controllers\Preferences;

use App\Support\Admin\RefererPage;
use App\Support\LocalPath;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /preferences`: every choice a signed-in person makes for themselves about this site (docs/design.md
 * section 5.4), in groups: Appearance, the theme; Advanced, the development bar. The account menu's entry
 * opens it in the modal (public/assets/modal.js); with script off it is a page of its own. Each choice is a
 * form of its own that acts as it is pressed, so the page has no Save, and Close goes back to the page it
 * was opened from, read from the Referer where it is an address of this frontend ({@see RefererPage}), or
 * the home page. It asks the API nothing of its own: each choice is read where it is kept
 * (App\Services\Theme\ThemeChoice, App\Services\DevBar\DevBarChoice). It is a page of the portal
 * (its route is named `portal.preferences`), so its shell reads who is calling first, alone, and the rest
 * of the shell's reads together after it (App\Http\Middleware\AskShellReads).
 */
final readonly class ShowPreferences
{
    /** The page's title. */
    public const string TITLE = 'Preferences';

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the page it was opened from.
     */
    public function __invoke(Request $request): Response
    {
        $from = RefererPage::path($request);
        $query = parse_url((string) $request->headers->get('referer'), PHP_URL_QUERY);
        $back = $from === null || $from === '/preferences' ? '/' : (is_string($query) && $query !== '' ? $from.'?'.$query : $from);

        return new Response($this->views->make('preferences.show', [
            'back' => LocalPath::orHome($back),
        ])->render());
    }
}
