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
 * `DELETE /admin/hardware/{hardwareId}/demonstration`: take a reader out of its demonstration, so
 * its next check is decided again (`clearHardwareDemonstration`, docs/design.md R576, D240). It
 * asks the person for no reauthentication.
 */
final readonly class EndDemonstration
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
     * End the demonstration.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The reader's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearHardwareDemonstration', ListHardware::rowForm($hardwareId), $this->urls->route('admin.hardware.index'));
        }
        $cleared = $this->api->clearHardwareDemonstration($hardwareId, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearHardwareDemonstration', ListHardware::rowForm($hardwareId), $this->urls->route('admin.hardware.index'), ['hardwareId' => $hardwareId]);
        }

        return $this->answers->done($this->urls->route('admin.hardware.index'), $cleared->name.' is back in use. Its next scan is checked as usual.');
    }
}
