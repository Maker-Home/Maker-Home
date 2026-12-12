<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits/checkout/pause`: the form that pauses public checkout with a reason
 * ({@see PausePublicCheckout}), as a page of its own, which the public checkout page opens in a modal
 * over itself. With script off it is this page. After a refusal it is drawn again with the API's words
 * and what was typed. It reads how checkout stands for its version tag alone, which the form carries
 * ({@see RecordTags}): the API decides when the form is sent.
 */
final readonly class ShowPausePublicCheckout
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  The refusal of the form's last sending.
     * @param  AdminResponses  $responses  The page when the API refuses the read.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private Factory $views,
        private AdminFeedback $feedback,
        private AdminResponses $responses,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $state = $this->pool->readCheckoutState()->answer();
        if ($state instanceof Refusal) {
            return $this->responses->refusedPage($state, 'readCheckoutState', 'Pause checkout');
        }

        return new Response($this->views->make('admin.limits.pause', [
            'refusal' => $this->feedback->refusal(),
            'etag' => RecordTags::forForm($request, null, $state->etag),
        ])->render());
    }
}
