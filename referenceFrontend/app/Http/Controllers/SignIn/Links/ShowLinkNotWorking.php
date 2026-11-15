<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\RefusalCode;
use App\Enums\SignInRefusal;
use App\Http\Controllers\SignIn\SignInWithPassword;
use App\Services\Admin\AdminFeedback;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /signIn/linkNotWorking`: the one page for an emailed link that does not work, whether it was
 * used, ran out, was never sent or is not for this browser (docs/design.md SEC-20, SEC-32). Where the
 * server refused to open a link for another reason, such as a wait or being out of reach, the page shows
 * that refusal in the server's words in place of the sentence. A link refused because this site's key may
 * not sign people in is the sign-in form's own page for it, the one page every sign-in page answers it
 * with, drawn here and never at the landing's address.
 */
final readonly class ShowLinkNotWorking
{
    /**
     * @param  AdminFeedback  $feedback  A refusal of opening the link, to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private AdminFeedback $feedback,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $refusal = $this->feedback->refusal();
        if ($refusal?->knownCode() === RefusalCode::PermissionMissing) {
            return SignInWithPassword::refused($this->views, SignInRefusal::KeyMayNotSignIn);
        }

        return new Response($this->views->make('signIn.links.linkNotWorking', [
            'refusal' => $refusal,
        ])->render());
    }
}
