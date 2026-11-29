<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Hardware\HardwarePresets;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/hardware/{hardwareId}/key`: Set up, in a piece's More (docs/design.md HW-3, HW-4): make
 * the key of a piece that holds no working key, with `makeIntegrationKey`, the piece's name as the key's
 * name, its id, and its type's preset from the catalogue ({@see HardwarePresets}). Making a key asks a
 * recent reauthentication, so the person may first confirm it is them, and the press is then sent again.
 * The key is a secret shown once, so the answer is the one-time key page, headed "Set up" and the piece's
 * name, as a whole page of its own: the form takes no idempotency key, since a kept answer would keep the
 * key. A refusal, the piece taken by another key among them, goes back to the piece's page, said as its
 * notice ({@see ShowHardware::ACT_FORM}).
 */
final readonly class SetUpHardwareKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  HardwarePresets  $presets  What the key is made with.
     * @param  FormOutcome  $outcome  Back to the piece's page with the refusal, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The piece's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private HardwarePresets $presets,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Make the key and show it, once.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse|Response
    {
        $backTo = $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]);
        $form = ShowHardware::ACT_FORM;
        $piece = $this->api->readHardware($hardwareId);
        if ($piece instanceof Refusal) {
            return $this->outcome->refused($request, $piece, 'readHardware', $form, $backTo);
        }
        $made = $this->api->makeIntegrationKey($this->presets->setUp($piece));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'makeIntegrationKey', $form, $backTo, []);
        }

        return new Response($this->views->make('admin.keys.made', ['made' => $made, 'heading' => 'Set up '.$piece->name, 'fromHardware' => $backTo, 'again' => null])->render(), 201);
    }
}
