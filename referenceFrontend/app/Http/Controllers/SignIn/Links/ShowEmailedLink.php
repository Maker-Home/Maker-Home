<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\LinkPaths;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /signIn/emailedLink`: the page a sign-in link leads to once it has landed (docs/design.md SEC-20,
 * SEC-32, S-13). It says whose sign-in the link is, by name and address, and whose sign-in in this
 * browser a press replaces, as the server said when the link was opened, and has the one button that
 * presses it, which carries the opening's id. Opening it does nothing. With no sign-in link opened in this
 * browser, it is the page that says the link does not work. Drawn after a press of a page that showed
 * another link, it says that nothing was done and that this is the link open now. It names a person, so
 * nothing between keeps it.
 */
final readonly class ShowEmailedLink
{
    /**
     * @param  LinkPages  $pages  The link this browser opened.
     * @param  AdminFeedback  $feedback  A refusal of the press, to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkPages $pages,
        private AdminFeedback $feedback,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $opened = $this->pages->opened();
        if ($opened === null || ! $opened->signsIn()) {
            return new RedirectResponse(LinkPaths::LINK_NOT_WORKING, 303);
        }

        return new Response($this->views->make('signIn.links.emailedLink', [
            'opened' => $opened,
            'refusal' => $this->feedback->refusal(),
            'anotherOpening' => $this->pages->anotherOpeningWasSent(),
        ])->render(), 200, ['Cache-Control' => 'no-store']);
    }
}
