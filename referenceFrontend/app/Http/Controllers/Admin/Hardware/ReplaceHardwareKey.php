<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\ReplaceIntegrationKeyRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/hardware/{hardwareId}/keys/{integrationKeyId}/replacements`: Replace key, which gives a set-up
 * piece's key a new value, the old one stopping at once, and so sets the piece up again (HW-4, HW-6, API-22).
 *
 * The key stays tied to the piece and keeps its networks. Replacing asks a reauthentication, so the person may
 * first confirm it is them. The new value is a secret shown once, so the answer is the one-time key page, a
 * whole page of its own, and the form takes no idempotency key. A refusal goes back to the piece's page as its
 * notice. For a piece whose type says its key is sent, the address typed is sent with it, and the key page
 * says whether the piece took it.
 */
final readonly class ReplaceHardwareKey
{
    /**
     * @param  FormOutcome  $outcome  Back to the piece's page with the refusal, or on to the dialog that confirms it is you.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Replace the key and show the new value, once.
     */
    public function __invoke(Request $request, string $hardwareId, string $integrationKeyId): RedirectResponse|Response
    {
        // The box of a piece whose key is sent carries its address (HW-4); any other carries none.
        $sendTo = trim(FormInput::text($request, 'sendTo'));
        if ($sendTo === '' && $request->has('sendTo')) {
            // The box drew the address, so the piece's key is sent: a key replaced and never sent would cut it off.
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, SetUpHardwareKey::NO_ADDRESS, ['sendTo' => SetUpHardwareKey::NO_ADDRESS]), ShowHardware::ACT_FORM, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]));
        }
        $made = $this->api->replaceIntegrationKey($integrationKeyId, new ReplaceIntegrationKeyRequest($sendTo === '' ? Omitted::Field : $sendTo));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'replaceIntegrationKey', ShowHardware::ACT_FORM, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), ['integrationKeyId' => $integrationKeyId]);
        }
        $name = $made->integrationKey->hardware->name ?? $made->integrationKey->name;
        $type = $made->integrationKey->hardware?->type;

        return new Response($this->views->make('admin.keys.made', ['made' => $made, 'heading' => 'Set up '.$name.' again', 'fromHardware' => $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), 'again' => 'Don\'t reload this page: that can replace the key again, and this one would stop working.', 'type' => $type])->render(), 201);
    }
}
