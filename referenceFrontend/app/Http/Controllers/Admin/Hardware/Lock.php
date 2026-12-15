<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/hardware/{hardwareId}/unlock`: end an admin's unlock of a piece now (`lockHardware`,
 * docs/design.md HW-16). It ends that unlock and nothing else: where a session still holds the place
 * unlocked, the notice says so, and until when. It asks the person for no reauthentication.
 */
final readonly class Lock
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  On to the piece's page once it is done.
     * @param  UrlGenerator  $urls  The piece's page.
     * @param  FormOutcome  $outcome  Back to the piece's page with the refusal said as its notice.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Lock it.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $page = $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'lockHardware', ShowHardware::ACT_FORM, $page);
        }
        $locked = $this->api->lockHardware($hardwareId, $etag);
        if ($locked instanceof Refusal) {
            return $this->outcome->refused($request, $locked, 'lockHardware', ShowHardware::ACT_FORM, $page, ['hardwareId' => $hardwareId]);
        }
        $still = $locked->unlockedFor !== null ? ' '.$locked->unlockedFor->name.' still keeps it unlocked.' : '';

        return $this->responses->shown($page, ShowHardware::DETAILS);
    }
}
