<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/hardware/{hardwareId}/key`: revoke a piece of hardware, so it stops working at once
 * (`revokeHardwareKey`, docs/design.md R586). The server may ask the person to confirm it is them.
 */
final readonly class RevokeHardware
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  On to the Hardware page once it is done.
     * @param  UrlGenerator  $urls  The Hardware page.
     * @param  FormOutcome  $outcome  Back to the Hardware page with a refusal beside the piece's row, or on to the dialog.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Revoke it.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'revokeHardwareKey', ListHardware::rowForm($hardwareId), $this->urls->route('admin.hardware.index'));
        }
        $revoked = $this->api->revokeHardwareKey($hardwareId, $etag);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokeHardwareKey', ListHardware::rowForm($hardwareId), $this->urls->route('admin.hardware.index'), ['hardwareId' => $hardwareId]);
        }

        return $this->answers->done($this->urls->route('admin.hardware.index'), $revoked->name.' is revoked and works no more. Set it up again to bring it back.');
    }
}
