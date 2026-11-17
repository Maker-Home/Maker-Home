<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/hardware/{hardwareId}/setUps`: make a new set-up code for a piece of hardware that holds no
 * working key (`startHardwareSetUp`, docs/design.md R586), which asks the person to confirm it is them
 * where no recent confirmation stands. The code is shown on the page that answers this request and on no
 * other. Hardware that is already set up is refused by the server, which says to revoke it first.
 */
final readonly class StartSetUp
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the Hardware page, or on to the dialog.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * Make the code and show it, once.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse|Response
    {
        $setUp = $this->api->startHardwareSetUp($hardwareId);
        if ($setUp instanceof Refusal) {
            return $this->answers->actionRefused($setUp, 'startHardwareSetUp', ['hardwareId' => $hardwareId], $request);
        }

        return new Response($this->views->make('admin.hardware.setUp', ['name' => null, 'hardwareId' => $hardwareId, 'setUp' => $setUp, 'heading' => 'Set up the hardware'])->render(), 201);
    }
}
