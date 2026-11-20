<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareState;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\HardwareWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/screen`: the form that changes what a piece of hardware shows while
 * it waits (docs/design.md R519, INT-14): the name of a screen and up to {@see ChangeScreen::MOST_LINES}
 * named lines, filled in with what it shows now. For a type that states its layouts, the form is one
 * select of those layouts and None, with the present one chosen, and no lines. A form's own page, which the Hardware page opens in a
 * modal. Retired hardware is not changed: the browser is sent to the Hardware page.
 */
final readonly class ShowChangeScreen
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  UrlGenerator  $urls  The Hardware page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The form, or the Hardware page for hardware that is retired.
     *
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(string $hardwareId): Response|RedirectResponse
    {
        $hardware = $this->api->readHardware($hardwareId);
        if ($hardware instanceof Refusal) {
            return $this->answers->refusedPage($hardware, 'readHardware', 'Edit screen');
        }
        if ($hardware->state === HardwareState::Retired) {
            return new RedirectResponse($this->urls->route('admin.hardware.index'), 303);
        }

        return new Response($this->views->make('admin.hardware.screen', ['hardware' => $hardware, 'lines' => ChangeScreen::MOST_LINES, 'layouts' => HardwareWords::layouts($hardware)])->render());
    }
}
