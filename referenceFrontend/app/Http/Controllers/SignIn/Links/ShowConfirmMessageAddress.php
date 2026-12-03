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
 * `GET /signIn/confirmMessageAddress`: the page the link sent to an address for messages leads to once
 * it has landed (docs/design.md SEC-14, SEC-32, API-13, R242). It says in plain words what pressing does,
 * that notifications about a member's record will come to the address, and names nobody, since the
 * address may be somebody else's; it has the one button that confirms it, which carries the opening's id.
 * Opening it does nothing. With no such link opened in this browser, it is the page that says the link
 * does not work. Drawn after a press of a page that showed another link, it says that nothing was done
 * and that this is the link open now. It names an address, so nothing between keeps it.
 */
final readonly class ShowConfirmMessageAddress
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
        if ($opened === null || ! $opened->is(FrontendLinkType::MessageAddress)) {
            return new RedirectResponse(LinkPaths::LINK_NOT_WORKING, 303);
        }

        return new Response($this->views->make('signIn.links.confirmMessageAddress', [
            'opened' => $opened,
            'refusal' => $this->feedback->refusal(),
            'anotherOpening' => $this->pages->anotherOpeningWasSent(),
        ])->render(), 200, ['Cache-Control' => 'no-store']);
    }
}
