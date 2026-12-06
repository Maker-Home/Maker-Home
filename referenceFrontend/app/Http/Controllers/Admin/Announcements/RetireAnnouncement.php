<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/announcements/{announcementId}`: Delete an announcement, from the box in More on its page
 * that asks first (docs/design.md MSG-12, retireAnnouncement), with the version tag the page was drawn with.
 * It comes off the homes and stays on record, ended; what was sent stays sent. Done, its page is redrawn in
 * place, ended; refused, the API's words stand under the head as the page's notice. Either way the page
 * keeps the place it was opened from.
 */
final readonly class RetireAnnouncement
{
    /** The form's name on its page. */
    public const string FORM = 'announcementRetire';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The announcement's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $announcementId  The announcement's id, from the path.
     */
    public function __invoke(Request $request, string $announcementId): RedirectResponse
    {
        $page = $this->urls->route('admin.announcements.show', ['announcementId' => $announcementId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireAnnouncement', self::FORM, $page);
        }
        $retired = $this->api->retireAnnouncement($announcementId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireAnnouncement', self::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowAnnouncement::WHOLE);
    }
}
