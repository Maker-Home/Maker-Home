<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/hardware/{hardwareId}/keys/{integrationKeyId}/replacements`: Replace key, on the Hardware
 * page (docs/design.md HW-4, API-22): give a set-up piece's key a new value with `replaceIntegrationKey`,
 * the old one stopping at once, which is how a device is set up again; the key stays tied to the piece and
 * keeps its networks. It asks a reauthentication, so the person may first confirm it is them. The new
 * value is a secret shown once, so the answer is the one-time key page, headed "Set up" and the piece's
 * name and "again", as a whole page of its own, and the form takes no idempotency key. A refusal goes back
 * to the piece's page, said as its notice ({@see ShowHardware::ACT_FORM}).
 */
final readonly class ReplaceHardwareKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the piece's page with the refusal, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The piece's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Replace the key and show the new value, once.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareId  The piece's id.
     * @param  string  $integrationKeyId  Its key's id.
     */
    public function __invoke(Request $request, string $hardwareId, string $integrationKeyId): RedirectResponse|Response
    {
        $made = $this->api->replaceIntegrationKey($integrationKeyId);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'replaceIntegrationKey', ShowHardware::ACT_FORM, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), ['integrationKeyId' => $integrationKeyId]);
        }
        $name = $made->integrationKey->hardware->name ?? $made->integrationKey->name;

        return new Response($this->views->make('admin.keys.made', ['made' => $made, 'heading' => 'Set up '.$name.' again', 'fromHardware' => $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), 'again' => 'Don\'t reload this page: that can replace the key again, and this one would stop working.'])->render(), 201);
    }
}
