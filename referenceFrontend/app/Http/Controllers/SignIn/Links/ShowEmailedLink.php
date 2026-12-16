<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\LinkPages;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /sign-in/link` with no secret in its query: the page a sign-in link leads to once it has landed, at the
 * landing's own address with the secret left out of it (docs/design.md SEC-20, SEC-32, S-13), which
 * {@see OpenLink} draws. It says whose sign-in the link is, by name and address, and whose sign-in in this
 * browser a press replaces, as the server said when the link was opened, and has the one button that presses
 * it, which carries the opening's id. Opening it does nothing. With no sign-in link opened in this browser,
 * after the server said it does not work, or after a landing that was refused or failed, it is the page that
 * says the link does not work ({@see LinkPages::notWorking()}), with that refusal in the server's words. Drawn
 * after a press of a page that showed another link, it says that nothing was done and that this is the link
 * open now. It names a person, so nothing between keeps it.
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
    public function __invoke(): Response
    {
        $opened = $this->pages->opened();
        if ($opened === null || ! $opened->signsIn() || $this->pages->landingWasRefused() || $this->pages->notWorkingWasSaid()) {
            return $this->pages->notWorking();
        }

        return new Response($this->views->make('signIn.links.emailedLink', [
            'opened' => $opened,
            'refusal' => $this->feedback->refusal(),
            'anotherOpening' => $this->pages->anotherOpeningWasSent(),
        ])->render(), 200, ['Cache-Control' => 'no-store']);
    }
}
