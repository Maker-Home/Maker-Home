<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\Services\Admin\AdminFeedback;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /signIn/reset`: ask for a link that sets a new password (docs/design.md SEC-16, SEC-20). One
 * field, the address, which is put back after a refusal; the answer is the same whether or not the
 * address is on file.
 */
final readonly class ShowReset
{
    /**
     * @param  AdminFeedback  $feedback  A refusal of the request, to show.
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
        return new Response($this->views->make('signIn.links.reset', [
            'refusal' => $this->feedback->refusal(),
        ])->render());
    }
}
