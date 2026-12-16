<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\FrontendLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\LinkPages;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /sign-in/new-password`: the password a set-up link or a reset link sets (docs/design.md SEC-20, MEM-4,
 * OPS-31, R141), headed "Choose your password" for a set-up link and "Choose a new password" for a reset link,
 * and reached from the link's landing, or from the second factor's step for the link once the server answers
 * that a new password is needed. It says the least and the suggested length the server answered when the link
 * was opened, where this browser kept them, and asks for the password once; whether it is one the account
 * takes is the server's to say. The form carries the opening's id. Drawn after a password sent from a page
 * drawn for another link, it says that nothing was done and that this is the link open now. Drawn after the
 * server said the link does not work, it is the page that says so. The field is always drawn empty, a refusal
 * included, and nothing between keeps the page.
 */
final readonly class ShowNewPassword
{
    /**
     * @param  LinkPages  $pages  The link this browser opened.
     * @param  AdminFeedback  $feedback  A refusal of the password, to show.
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
        if ($this->pages->notWorkingWasSaid()) {
            return $this->pages->notWorking();
        }
        $opened = $this->pages->opened();
        $opened = $opened !== null && $opened->setsPassword() ? $opened : null;

        return new Response($this->views->make('signIn.links.newPassword', [
            'opened' => $opened,
            'setUp' => $opened !== null && $opened->is(FrontendLinkType::SetUp),
            'refusal' => $this->feedback->refusal(),
            'anotherOpening' => $this->pages->anotherOpeningWasSent(),
        ])->render(), 200, ['Cache-Control' => 'no-store']);
    }
}
