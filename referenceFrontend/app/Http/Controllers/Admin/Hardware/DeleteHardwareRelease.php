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
 * `DELETE /admin/hardware/releases/{hardwareReleaseId}`: Delete on a release in the Hardware page's Releases,
 * behind its confirm (HW-15).
 *
 * Deleting asks a recent reauthentication, so the person may first confirm it is them, and the press is then
 * sent again. The Hardware page says so, or draws the refusal in the card in the server's words, as for a
 * release a reader states it runs.
 */
final readonly class DeleteHardwareRelease
{
    /** The form's name on the Hardware page. */
    public const string FORM = 'releaseDelete';

    /**
     * @param  FormOutcome  $outcome  Back to the Hardware page, or on to the dialog that confirms it is you.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Delete it.
     *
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
