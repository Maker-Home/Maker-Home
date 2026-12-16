<?php

declare(strict_types=1);

namespace App\Http\Controllers\DevBar;

use App\Services\Admin\FormOutcome;
use App\Services\DevBar\DevBarChoice;
use App\Support\Admin\RefererPage;
use App\Support\LocalPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /dev-bar`: keep whether the signed-in person has the development bar drawn at the foot of each page
 * (docs/design.md section 5.4, API-27). The Development bar of Preferences sends it as a form: `devBar`,
 * `on` or `off`. It keeps the choice in this browser's cookie and in the frontend's app data for the person
 * ({@see DevBarChoice::choose()}), and sends the browser back to the page the form was sent from, read
 * from the Referer where it is an address of this frontend, with its query ({@see RefererPage}), which is
 * then drawn with the bar or without it. With script off that is Preferences' own page, loaded again; with
 * script the choice acts in place: that page is read and its row and the bar's part drawn again
 * (public/assets/parts.js), or, in the modal, Preferences is drawn again in it and the bar on the page under
 * it once it closes (public/assets/modal.js). A word that is neither is refused and keeps
 * nothing; a form sent from anywhere else, or with no Referer, sends the browser to the home page. A server
 * that does not keep the person's choice does not stop the page: the cookie still holds it.
 */
final readonly class ChooseDevBar
{
    /** The field that names the choice. */
    public const string FIELD = 'devBar';

    /**
     * @param  DevBarChoice  $choice  The person's choice.
     * @param  FormOutcome  $outcome  Back to the page the choice was made on.
     */
    public function __construct(
        private DevBarChoice $choice,
        private FormOutcome $outcome,
    ) {}

    /**
     * Keep the choice and go back.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $word = $request->input(self::FIELD);
        $on = DevBarChoice::fromKept(is_string($word) ? $word : null);
        if ($on === null) {
            return new Response('', 422, ['Cache-Control' => 'no-store']);
        }
        $this->choice->choose($on);
        $path = RefererPage::path($request) ?? '/';
        $query = parse_url((string) $request->headers->get('referer'), PHP_URL_QUERY);
        $back = is_string($query) && $query !== '' ? $path.'?'.$query : $path;

        return $this->outcome->showKept(LocalPath::orHome($back));
    }
}
