<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/keys/{integrationKeyId}/revoke`: the box that revokes a set-up
 * piece's key (docs/design.md HW-4, API-22), a form's own page that a piece's page opens in a modal. It
 * reads the key (`readIntegrationKey`) for its version tag, which the form sends back, and asks "Revoke"
 * the piece's key, saying it stops working at once.
 */
final readonly class ShowRevokeHardwareKey
{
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
     * The box.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $hardwareId  The piece's id.
     * @param  string  $integrationKeyId  Its key's id.
     */
    public function __invoke(Request $request, string $hardwareId, string $integrationKeyId): Response
    {
        $this->access->token();
        $key = $this->pool->readIntegrationKey($integrationKeyId)->answer();
        if ($key instanceof Refusal) {
            return $this->responses->refusedPage($key, 'readIntegrationKey', 'Revoke the key');
        }

        return new Response($this->views->make('admin.hardware.revokeKey', [
            'key' => $key,
            'hardwareId' => $hardwareId,
            'name' => $key->hardware->name ?? $key->name,
            'etag' => RecordTags::forForm($request, RevokeHardwareKey::FORM, $key->etag),
        ])->render());
    }
}
