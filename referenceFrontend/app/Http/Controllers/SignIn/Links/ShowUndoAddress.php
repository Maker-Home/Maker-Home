<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\FrontendLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\LinkPaths;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /signIn/undoAddress`: the page the link sent to an old sign-in address leads to once it has
 * landed (docs/design.md MEM-21, SEC-32, API-13, R95). It says that pressing puts this address back as the
 * sign-in address and signs the person out everywhere, and has the one button that does it, which carries
 * the opening's id. It names nobody, since the address may be nobody's now. Opening it does nothing. With
 * no such link opened in this browser, it is the page that says the link does not work. Drawn after a
 * press of a page that showed another link, it says that nothing was done and that this is the link open
 * now. Nothing between keeps it.
 */
final readonly class ShowUndoAddress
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
        if ($opened === null || ! $opened->is(FrontendLinkType::UndoSignInAddress)) {
            return new RedirectResponse(LinkPaths::LINK_NOT_WORKING, 303);
        }

        return new Response($this->views->make('signIn.links.undoAddress', [
            'opened' => $opened,
            'refusal' => $this->feedback->refusal(),
            'anotherOpening' => $this->pages->anotherOpeningWasSent(),
        ])->render(), 200, ['Cache-Control' => 'no-store']);
    }
}
