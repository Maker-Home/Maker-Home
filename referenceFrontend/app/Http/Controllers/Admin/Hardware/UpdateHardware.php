<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\InstallHardwareReleaseRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/hardware/{hardwareId}/release`: order a piece to run the release chosen (docs/design.md
 * HW-15), with `installHardwareRelease`, the piece's version tag and the version the form showed it stating,
 * and back to the piece's page, which says so. A refusal, as where the piece states another version by
 * now (`changedSinceRead`), draws the form again in the server's words, from the piece as it now stands.
 * Ordering asks a recent reauthentication: the person may first confirm it is them, and the order is then
 * sent again.
 */
final readonly class UpdateHardware
{
    /** The form's name on its page. */
    public const string FORM = 'update';

    /** The field of the release chosen. */
    public const string RELEASE_FIELD = 'releaseId';

    /** The field of the version the form showed the piece stating; left out where it stated none. */
    public const string STATED_FIELD = 'softwareVersion';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The piece's page and the form.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the release chosen, the version shown and the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.hardware.update', ['hardwareId' => $hardwareId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'installHardwareRelease', self::FORM, $backTo);
        }
        $releaseId = FormInput::filled($request, self::RELEASE_FIELD);
        if ($releaseId === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::Malformed->value, 'Choose a version.', [self::RELEASE_FIELD => 'Choose a version.']), self::FORM, $backTo, []);
        }
        $ordered = $this->api->installHardwareRelease($hardwareId, new InstallHardwareReleaseRequest($releaseId, FormInput::filled($request, self::STATED_FIELD)), $etag);
        if ($ordered instanceof Refusal) {
            return $this->outcome->refused($request, $ordered, 'installHardwareRelease', self::FORM, $backTo, ['hardwareId' => $hardwareId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), $ordered->release === null
            ? 'Update ordered for '.$ordered->name.'.'
            : 'Update to '.$ordered->release->version.' ordered for '.$ordered->name.'.');
    }
}
