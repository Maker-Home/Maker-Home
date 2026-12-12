<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/keys/{integrationKeyId}`: revoke a key, which stops working at once and stays listed as
 * revoked (`revokeIntegrationKey`, docs/design.md API-22, SEC-29). It asks for a recent reauthentication,
 * and goes with the key's version tag the box was drawn with ({@see RecordTags}).
 */
final readonly class RevokeIntegrationKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the key.
     * @param  UrlGenerator  $urls  The key's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Revoke the key.
     *
     * @param  Request  $request  The form.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.keys.show', ['integrationKeyId' => $integrationKeyId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('revokeIntegrationKey', $request, $backTo);
        }
        $revoked = $this->api->revokeIntegrationKey($integrationKeyId, $etag);
        if ($revoked instanceof Refusal) {
            return $this->responses->actionRefused($revoked, 'revokeIntegrationKey', ['integrationKeyId' => $integrationKeyId], $request, $backTo);
        }

        return $this->responses->shown($backTo, ShowIntegrationKey::DETAILS);
    }
}
