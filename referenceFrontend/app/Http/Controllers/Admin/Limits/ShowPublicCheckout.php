<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits/checkout`: how public checkout stands, since when and why (`readCheckoutState`),
 * and the checkout guard's alerts a page at a time (`listCheckoutAlerts`, docs/design.md SEC-12,
 * SEC-29). For a person the API says may manage it, the page offers to pause it, by a form of its own
 * ({@see ShowPausePublicCheckout}) opened in a modal, while no pause holds, and to resume it while one
 * does.
 */
final readonly class ShowPublicCheckout
{
    /** The page's title, which a refused page keeps. */
    public const string TITLE = 'Public checkout';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $permissions  Whether to offer pausing and resuming.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
        private CurrentPerson $permissions,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the alerts' cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $state = $this->api->readCheckoutState();
        if ($state instanceof Refusal) {
            return $this->answers->refusedPage($state, 'readCheckoutState', self::TITLE);
        }
        $alerts = $this->api->listCheckoutAlerts(FormInput::query($request, 'cursor'));
        if ($alerts instanceof Refusal) {
            return $this->answers->refusedPage($alerts, 'listCheckoutAlerts', self::TITLE);
        }

        return new Response($this->views->make('admin.limits.checkout', [
            'state' => $state,
            'alerts' => $alerts,
            'mayManage' => $this->permissions->holds(PermissionKey::SystemCheckoutManage),
        ])->render());
    }
}
