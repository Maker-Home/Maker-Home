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
 * `DELETE /admin/hardware/{hardwareId}`: retire a piece of hardware that is gone, so it works no more and
 * is kept on record only (`retireHardware`, docs/design.md D38). The server may ask the person to confirm
 * it is them.
 */
final readonly class RetireHardware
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
     * Retire it.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireHardware', ListHardware::rowForm($hardwareId), $this->urls->route('admin.hardware.index'));
        }
        $retired = $this->api->retireHardware($hardwareId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireHardware', ListHardware::rowForm($hardwareId), $this->urls->route('admin.hardware.index'), ['hardwareId' => $hardwareId]);
        }

        return $this->answers->done($this->urls->route('admin.hardware.index'), $retired->name.' was deleted. It works no more.');
    }
}
