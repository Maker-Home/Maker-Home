<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\LinkPages;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /sign-in/reset`: ask for a link that sets a new password (docs/design.md SEC-16, SEC-20). One
 * field, the address, which is put back after a refusal; the answer is the same whether or not the
 * address is on file. Straight after a request it says what every request is told, in place of the form,
 * kept for that one request ({@see LinkPages::sent()}): one sentence, which says what to do next and
 * names no address (SEC-16).
 */
final readonly class ShowReset
{
    /**
     * @param  LinkPages  $pages  Whether a link was just asked for.
     * @param  AdminFeedback  $feedback  A refusal of the request, to show.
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
        if ($this->pages->wasSent()) {
            return new Response($this->views->make('signIn.links.linkSent')->render());
        }

        return new Response($this->views->make('signIn.links.reset', [
            'refusal' => $this->feedback->refusal(),
        ])->render());
    }
}
