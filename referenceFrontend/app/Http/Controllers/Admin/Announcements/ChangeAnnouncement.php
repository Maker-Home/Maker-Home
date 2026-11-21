<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeAnnouncementRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/announcements/{announcementId}`: save an announcement's title and body from its form
 * (docs/design.md MSG-12, changeAnnouncement), with the version tag the form was drawn with, and go back
 * to its page, which the modal redraws in place. A refusal, a save made since by someone else among them,
 * goes back to the form in the API's words, with what was typed put back.
 */
final readonly class ChangeAnnouncement
{
    /** The form's name on its page. */
    public const string FORM = 'announcementChange';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the announcement's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form: `title`, `body` and the tag it was drawn with.
     * @param  string  $announcementId  The announcement's id, from the path.
     */
    public function __invoke(Request $request, string $announcementId): RedirectResponse
    {
        $form = $this->urls->route('admin.announcements.edit', ['announcementId' => $announcementId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeAnnouncement', self::FORM, $form);
        }
        $saved = $this->api->changeAnnouncement($announcementId, new ChangeAnnouncementRequest(FormInput::text($request, 'title'), FormInput::text($request, 'body')), $etag);
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, 'changeAnnouncement', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.announcements.show', ['announcementId' => $announcementId]), 'Saved.');
    }
}
