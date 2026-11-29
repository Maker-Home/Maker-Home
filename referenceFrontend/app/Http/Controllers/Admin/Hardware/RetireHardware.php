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
 * `DELETE /admin/hardware/{hardwareId}`: retire a piece of hardware that is gone, so it works no more and
 * is kept on record only (`retireHardware`, docs/design.md D38). The server may ask the person to confirm
 * it is them.
 */
final readonly class RetireHardware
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
     * Retire it.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireHardware', ShowHardware::ACT_FORM, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]));
        }
        $retired = $this->api->retireHardware($hardwareId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireHardware', ShowHardware::ACT_FORM, $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), ['hardwareId' => $hardwareId]);
        }

        return $this->answers->done($this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]), $retired->name.' was deleted. It works no more.');
    }
}
