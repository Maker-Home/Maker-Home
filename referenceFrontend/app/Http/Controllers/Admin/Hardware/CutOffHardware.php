<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/hardware/{hardwareId}/key`: cut a piece of hardware off, so it stops working at once
 * (`revokeHardwareKey`, docs/design.md R586). The server may ask the person to confirm it is them.
 */
final readonly class CutOffHardware
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the Hardware page, or on to the dialog.
     * @param  UrlGenerator  $urls  The Hardware page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cut it off.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $cut = $this->api->revokeHardwareKey($hardwareId);
        if ($cut instanceof Refusal) {
            return $this->answers->actionRefused($cut, 'revokeHardwareKey', ['hardwareId' => $hardwareId], $request);
        }

        return $this->answers->done($this->urls->route('admin.hardware.index'), $cut->name.' is cut off and works no more. Set it up again to bring it back.');
    }
}
