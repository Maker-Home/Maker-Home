<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeAnnouncementRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/announcements/{announcementId}`: save an announcement from its form (docs/design.md MSG-12,
 * changeAnnouncement), with the version tag the form was drawn with, and go back to its page, which the
 * modal redraws in place. It sends the title, the body, the website's choice and Ends, and Starts only
 * where the form drew it to be changed and it was changed; each moment sent back as the form showed it
 * keeps that moment ({@see OrganizationTime::fromFieldKeeping()}). An empty Ends, or a moment that cannot be
 * read, goes back to the form beside its field and nothing is sent. The API asks for a recent
 * reauthentication: the browser then goes to that dialog, whose one answer sends this form again as it was
 * ({@see FormOutcome::refused()}). A refusal, one for an announcement that has ended and a save made since
 * by someone else among them, goes back to the form in the API's words, with what was typed put back.
 */
final readonly class ChangeAnnouncement
{
    /** The form's name on its page. */
    public const string FORM = 'announcementChange';

    /** The suffix of the field that carries the moment a moment's field showed. */
    public const string SHOWN = 'Shown';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the announcement's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     * @param  OrganizationTime  $time  Reads Starts and Ends.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private OrganizationTime $time,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form: `title`, `body`, `websiteVisibility`, `endsAt`, `startsAt` where it
     *                            was drawn to be changed, each moment's `…Shown`, and the tag it was drawn with.
     * @param  string  $announcementId  The announcement's id, from the path.
     */
    public function __invoke(Request $request, string $announcementId): RedirectResponse
    {
        $form = $this->urls->route('admin.announcements.edit', ['announcementId' => $announcementId]);
        $endsAt = $this->moment($request, AnnouncementInput::ENDS);
        if ($endsAt === null) {
            $endsAt = new ShownRefusal(RefusalCode::Malformed->value, AnnouncementInput::NO_END, [AnnouncementInput::ENDS => AnnouncementInput::NO_END]);
        }
        $startsAt = $this->changedStart($request);
        if ($startsAt instanceof ShownRefusal) {
            return $this->back($request, $form, $startsAt);
        }
        if ($endsAt instanceof ShownRefusal) {
            return $this->back($request, $form, $endsAt);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeAnnouncement', self::FORM, $form);
        }
        $website = FormInput::text($request, AnnouncementInput::WEBSITE) === AnnouncementWebsiteVisibility::Everyone->value ? AnnouncementWebsiteVisibility::Everyone : AnnouncementWebsiteVisibility::SignedIn;
        $saved = $this->api->changeAnnouncement($announcementId, new ChangeAnnouncementRequest(FormInput::text($request, 'title'), FormInput::text($request, 'body'), $website, $startsAt, $endsAt), $etag);
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, 'changeAnnouncement', self::FORM, $form, ['announcementId' => $announcementId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.announcements.show', ['announcementId' => $announcementId]), 'Saved.');
    }

    /**
     * Back to the form with a fault found before anything was asked of the API, with what was typed.
     *
     * @param  Request  $request  The form.
     * @param  string  $form  The form's address.
     * @param  ShownRefusal  $fault  The fault.
     */
    private function back(Request $request, string $form, ShownRefusal $fault): RedirectResponse
    {
        $this->feedback->refused($fault, self::FORM);
        $request->flashExcept(['_token']);

        return new RedirectResponse($form, 303);
    }

    /**
     * Starts, where the form drew it to be changed and it differs from the moment it showed.
     *
     * @param  Request  $request  The form.
     * @return \DateTimeImmutable|ShownRefusal|Omitted The new start; a refusal for one that cannot be read;
     *                                                 left out where it was not drawn, is empty, or is
     *                                                 the moment it showed.
     */
    private function changedStart(Request $request): \DateTimeImmutable|ShownRefusal|Omitted
    {
        if (! $request->request->has(AnnouncementInput::STARTS)) {
            return Omitted::Field;
        }
        $startsAt = $this->moment($request, AnnouncementInput::STARTS);
        $shown = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, FormInput::text($request, AnnouncementInput::STARTS.self::SHOWN));
        if ($startsAt === null || ($startsAt instanceof \DateTimeImmutable && $shown !== false && $startsAt->getTimestamp() === $shown->getTimestamp())) {
            return Omitted::Field;
        }

        return $startsAt;
    }

    /**
     * One moment as typed, read in the organization's time, keeping the moment the field showed where it
     * was sent back unchanged.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field, as the operation names it.
     * @return \DateTimeImmutable|ShownRefusal|null Null for a field left empty.
     */
    private function moment(Request $request, string $field): \DateTimeImmutable|ShownRefusal|null
    {
        return $this->time->fromFieldKeeping(FormInput::text($request, $field), $field, FormInput::text($request, $field.self::SHOWN));
    }
}
