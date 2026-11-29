<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/hardware/{hardwareId}/demonstration`: take a reader out of its demonstration, so
 * its next check is decided again (`endHardwareDemonstration`, docs/design.md R576, D240). It
 * asks the person for no reauthentication.
 */
final readonly class EndDemonstration
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  On to the piece's page once it is done.
     * @param  UrlGenerator  $urls  The piece's page.
     * @param  FormOutcome  $outcome  Back to the piece's page with the refusal said as its notice, or on to the dialog.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * End the demonstration.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The reader's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'endHardwareDemonstration', ShowHardware::ACT_FORM, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::kept($request)]));
        }
        $cleared = $this->api->endHardwareDemonstration($hardwareId, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'endHardwareDemonstration', ShowHardware::ACT_FORM, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::kept($request)]), ['hardwareId' => $hardwareId]);
        }

        return $this->answers->done($this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::kept($request)]), $cleared->name.' is back in use. Its next scan is checked as usual.');
    }
}
