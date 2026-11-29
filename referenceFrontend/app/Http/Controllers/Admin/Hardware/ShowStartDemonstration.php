<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareState;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\ReaderDemonstrations;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/demonstration`: the form that puts a reader in a demonstration
 * (docs/design.md R576, D240), a form's own page that a piece's page opens in a modal. It offers the
 * reference reader's demonstrations ({@see ReaderDemonstrations}) and a field for another name, and an
 * end that may be left empty. Retired hardware is not changed: the browser is sent to the
 * piece's page.
 */
final readonly class ShowStartDemonstration
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  UrlGenerator  $urls  The piece's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The form, or the piece's page for hardware that is retired.
     *
     * @param  string  $hardwareId  The reader's id.
     */
    public function __invoke(string $hardwareId): Response|RedirectResponse
    {
        $hardware = $this->api->readHardware($hardwareId);
        if ($hardware instanceof Refusal) {
            return $this->answers->refusedPage($hardware, 'readHardware', 'Start a demonstration');
        }
        if ($hardware->state === HardwareState::Retired) {
            return new RedirectResponse($this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId]), 303);
        }

        return new Response($this->views->make('admin.hardware.demonstration', ['hardware' => $hardware, 'suggested' => ReaderDemonstrations::SUGGESTED])->render());
    }
}
