<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/hardware/releases/{hardwareReleaseId}`: Delete, behind its "are you sure", on a release
 * in the card Releases on the Hardware page (docs/design.md HW-15): `removeHardwareRelease`, and back to
 * the Hardware page, which says so, or draws the refusal in the card in the server's words, as for a
 * release a reader states it runs. Deleting asks a recent reauthentication, so the person may first
 * confirm it is them, and the press is then sent again.
 */
final readonly class DeleteHardwareRelease
{
    /** The form's name on the Hardware page. */
    public const string FORM = 'releaseDelete';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the Hardware page, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The Hardware page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Delete it.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareReleaseId  The release's id, from the path.
     */
    public function __invoke(Request $request, string $hardwareReleaseId): RedirectResponse
    {
        $back = $this->urls->route('admin.hardware.index');
        $removed = $this->api->removeHardwareRelease($hardwareReleaseId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeHardwareRelease', self::FORM, $back, ['hardwareReleaseId' => $hardwareReleaseId]);
        }

        return $this->outcome->shown($request, $back, 'hardwareReleases hardwareList hardwareHead');
    }
}
