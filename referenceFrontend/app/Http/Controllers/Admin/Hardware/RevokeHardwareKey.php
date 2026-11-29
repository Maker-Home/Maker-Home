<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/hardware/{hardwareId}/keys/{integrationKeyId}`: revoke a set-up piece's key, so the piece
 * stops working at once (`revokeIntegrationKey`, docs/design.md HW-4, API-22), with the key's version tag
 * the box was drawn with ({@see ShowRevokeHardwareKey}). It asks a recent reauthentication, so the person
 * may first confirm it is them. Done, the piece's page is redrawn in place with the piece revoked
 * and its Set up; a refusal goes back to the box, which the modal draws again with it.
 */
final readonly class RevokeHardwareKey
{
    /** The form's name on its page. */
    public const string FORM = 'revokeHardwareKey';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The piece's page and the box.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Revoke it.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id.
     * @param  string  $integrationKeyId  Its key's id.
     */
    public function __invoke(Request $request, string $hardwareId, string $integrationKeyId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.hardware.revokeKey', ['hardwareId' => $hardwareId, 'integrationKeyId' => $integrationKeyId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'revokeIntegrationKey', self::FORM, $backTo);
        }
        $revoked = $this->api->revokeIntegrationKey($integrationKeyId, $etag);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokeIntegrationKey', self::FORM, $backTo, ['integrationKeyId' => $integrationKeyId]);
        }
        $name = $revoked->hardware->name ?? $revoked->name;

        return $this->outcome->done($request, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), $name.'\'s key is revoked. It stopped working at once. Set it up again to bring it back.');
    }
}
