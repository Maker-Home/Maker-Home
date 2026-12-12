<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits/checkout`: how public checkout stands, since when and why (`readCheckoutState`),
 * and the checkout guard's alerts a page at a time (`listCheckoutAlerts`, docs/design.md SEC-12,
 * SEC-29). For a person who may make each call, the page offers to pause it, by a form of its own
 * ({@see ShowPausePublicCheckout}) opened in a modal, while no pause holds, and to resume it while one
 * does. Each acts in place (public/assets/parts.js): the pause's save and Resume redraw the page's head,
 * with the one button that now applies, and the status ({@see self::PARTS}).
 */
final readonly class ShowPublicCheckout
{
    /** The page's title, which a refused page keeps. */
    public const string TITLE = 'Public checkout';

    /** The parts a pause or a resume redraws: the head, with Pause or Resume, and the status. */
    public const string PARTS = 'checkoutHead checkoutState';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the alerts' cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $askedState = $this->pool->readCheckoutState();
        $askedAlerts = $this->pool->listCheckoutAlerts(FormInput::query($request, 'cursor'), returnTotalSize: true);
        $state = $askedState->answer();
        if ($state instanceof Refusal) {
            return $this->responses->refusedPage($state, 'readCheckoutState', self::TITLE);
        }
        $alerts = $askedAlerts->answer();
        if ($alerts instanceof Refusal) {
            return $this->responses->refusedPage($alerts, 'listCheckoutAlerts', self::TITLE);
        }

        return new Response($this->views->make('admin.limits.checkout', [
            'state' => $state,
            'alerts' => $alerts,
        ])->render());
    }
}
