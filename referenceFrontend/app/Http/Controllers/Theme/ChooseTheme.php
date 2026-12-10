<?php

declare(strict_types=1);

namespace App\Http\Controllers\Theme;

use App\Enums\Theme;
use App\Services\Admin\FormOutcome;
use App\Services\Theme\ThemeChoice;
use App\Support\Admin\RefererPage;
use App\Support\LocalPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /theme`: keep the site's theme a person chose, Light, Dark or Auto (docs/design.md section 5.4,
 * API-27), for anyone, signed in or not. The control of Preferences (<x-feature::preferences.theme-choice>) sends it as a form:
 * `theme`, one of the three words. It keeps the choice in this browser's cookie and, for a signed-in
 * person, in the frontend's app data for them ({@see ThemeChoice::choose()}), and sends the browser back
 * to the page the form was sent from, read from the Referer where it is an address of this frontend, with
 * its query ({@see RefererPage}), which is then drawn in the theme: so with script off the control works
 * by the form. With script, public/assets/theme.js has
 * already shown the page in the theme and sends the same form in the background, reading nothing of the
 * answer. A word that is not one of the three is refused and keeps nothing; a form sent from anywhere
 * else, with no Referer, or with one whose path is not a path of the frontend ({@see LocalPath}), sends
 * the browser to the home page. A server that does not keep the person's choice
 * does not stop the page: the cookie still holds it, and the person sees the page in the theme.
 */
final readonly class ChooseTheme
{
    /** The field that names the theme. */
    public const string THEME_FIELD = 'theme';

    /**
     * @param  ThemeChoice  $theme  The person's choice.
     * @param  FormOutcome  $outcome  Back to the page the choice was made on.
     */
    public function __construct(
        private ThemeChoice $theme,
        private FormOutcome $outcome,
    ) {}

    /**
     * Keep the choice and go back.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $word = $request->input(self::THEME_FIELD);
        $theme = Theme::fromKept(is_string($word) ? $word : null);
        if ($theme === null) {
            return new Response('', 422, ['Cache-Control' => 'no-store']);
        }
        $this->theme->choose($theme);
        $path = RefererPage::path($request) ?? '/';
        $query = parse_url((string) $request->headers->get('referer'), PHP_URL_QUERY);
        $back = is_string($query) && $query !== '' ? $path.'?'.$query : $path;

        return $this->outcome->showKept(LocalPath::orHome($back));
    }
}
