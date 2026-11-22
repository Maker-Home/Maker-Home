<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/keys/{integrationKeyId}/revoke`: the box that revokes a set-up
 * piece's key (docs/design.md HW-4, API-22), a form's own page that the Hardware page opens in a modal. It
 * reads the key (`readIntegrationKey`) for its version tag, which the form sends back, and asks "Revoke"
 * the piece's key, saying it stops working at once.
 */
final readonly class ShowRevokeHardwareKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The box.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $hardwareId  The piece's id.
     * @param  string  $integrationKeyId  Its key's id.
     */
    public function __invoke(Request $request, string $hardwareId, string $integrationKeyId): Response
    {
        $key = $this->api->readIntegrationKey($integrationKeyId);
        if ($key instanceof Refusal) {
            return $this->answers->refusedPage($key, 'readIntegrationKey', 'Revoke the key');
        }

        return new Response($this->views->make('admin.hardware.revokeKey', [
            'key' => $key,
            'hardwareId' => $hardwareId,
            'name' => $key->hardware->name ?? $key->name,
            'etag' => RecordTags::forForm($request, RevokeHardwareKey::FORM, $key->etag),
        ])->render());
    }
}
