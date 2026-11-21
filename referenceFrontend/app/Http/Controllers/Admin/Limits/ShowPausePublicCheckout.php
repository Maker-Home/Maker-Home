<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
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
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  The refusal of the form's last sending.
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses the read.
     */
    public function __construct(
        private Factory $views,
        private AdminFeedback $feedback,
        private ApiClient $api,
        private AdminAnswers $answers,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $state = $this->api->readCheckoutState();
        if ($state instanceof Refusal) {
            return $this->answers->refusedPage($state, 'readCheckoutState', 'Pause checkout');
        }

        return new Response($this->views->make('admin.limits.pause', [
            'refusal' => $this->feedback->refusal(),
            'etag' => RecordTags::forForm($request, null, $state->etag),
        ])->render());
    }
}
