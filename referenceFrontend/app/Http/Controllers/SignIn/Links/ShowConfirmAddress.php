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
 * `GET /signIn/confirmAddress`: the page the link sent to a new sign-in address leads to once it has
 * landed (docs/design.md MEM-21, SEC-16, SEC-32, API-13). It says which address is about to become the
 * sign-in address, and that messages go there too only where the server said confirming moves them, and
 * has the one button that confirms it, which carries the opening's id. Opening it does nothing, and it
 * signs nobody in. With no such link opened in this browser, it is the page that says the link does not
 * work. Drawn after a press of a page that showed another link, it says that nothing was done and that
 * this is the link open now. It names an address, so nothing between keeps it.
 */
final readonly class ShowConfirmAddress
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
        if ($opened === null || ! $opened->is(FrontendLinkType::SignInAddress)) {
            return new RedirectResponse(LinkPaths::LINK_NOT_WORKING, 303);
        }

        return new Response($this->views->make('signIn.links.confirmAddress', [
            'opened' => $opened,
            'refusal' => $this->feedback->refusal(),
            'anotherOpening' => $this->pages->anotherOpeningWasSent(),
        ])->render(), 200, ['Cache-Control' => 'no-store']);
    }
}
