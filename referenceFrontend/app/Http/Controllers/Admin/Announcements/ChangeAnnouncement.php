<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\Announcement;
use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeAnnouncementRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/announcements/{announcementId}`: save an announcement from its page, which is its form, by the
 * head's Save (docs/design.md MSG-12, changeAnnouncement), with the version tag the form was drawn with, and
 * go back to its page, which the press redraws in place. A form sent as it was drawn (the hidden field
 * {@see self::DRAWN}, as {@see self::drawn()} writes it) calls nothing. Otherwise it sends the title, the
 * body, the website's choice and Ends, and Starts only where the form drew it to be changed and it was
 * changed; each moment sent back as the form showed it keeps that moment
 * ({@see OrganizationTime::fromFieldKeeping()}). An empty Ends, or a moment that cannot be read, goes back
 * to the page beside its field and nothing is sent. The API asks for a recent reauthentication: the form is
 * sent to the page's own address, which GET opens as the page, so the dialog is drawn over the page, and its
 * one answer sends this form again as it was ({@see FormOutcome::refused()}). A refusal, one for an
 * announcement that has ended and a save made since by someone else among them, goes back to the page in
 * the API's words, with what was typed put back. Every answer keeps the place the page was opened from,
 * from its query or, after the dialog, from the form's fields ({@see OpenedFrom::keptOrSent()}).
 */
final readonly class ChangeAnnouncement
{
    /** The form's name on its page. */
    public const string FORM = 'announcementChange';

    /** The suffix of the field that carries the moment a moment's field showed. */
    public const string SHOWN = 'Shown';

    /** The hidden field of the fields as the form was drawn, as {@see self::drawn()} writes them. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the announcement's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  OrganizationTime  $time  Reads Starts and Ends.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private OrganizationTime $time,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form: `title`, `body`, `websiteVisibility`, `endsAt`, `startsAt` where it
     *                            was drawn to be changed, each moment's `…Shown`, the fields as drawn, and the
     *                            tag it was drawn with.
     * @param  string  $announcementId  The announcement's id, from the path.
     */
    public function __invoke(Request $request, string $announcementId): RedirectResponse
    {
        $form = $this->urls->route('admin.announcements.show', ['announcementId' => $announcementId, ...OpenedFrom::keptOrSent($request)]);
        if (self::typed($request) === FormInput::text($request, self::DRAWN)) {
            return $this->outcome->done($request, $form, 'Nothing changed');
        }
        $endsAt = $this->moment($request, AnnouncementInput::ENDS);
        if ($endsAt === null) {
            $endsAt = new ShownRefusal(RefusalCode::InvalidArgument->value, AnnouncementInput::NO_END, [AnnouncementInput::ENDS => AnnouncementInput::NO_END]);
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

        return $this->outcome->done($request, $form, 'Announcement saved');
    }

    /**
     * The fields of an announcement as its page draws them, written as {@see typed()} writes what a form sends:
     * its title, its body, its website's choice, Ends, and Starts where the page draws it to be changed, each
     * moment as its field shows it in the organization's time.
     *
     * @param  Announcement  $announcement  The announcement as read.
     * @param  OrganizationTime  $time  The organization's time, in which the moments are drawn.
     * @param  bool  $startEditable  Whether Starts is drawn to be changed.
     */
    public static function drawn(Announcement $announcement, OrganizationTime $time, bool $startEditable): string
    {
        $website = $announcement->websiteVisibility instanceof AnnouncementWebsiteVisibility ? $announcement->websiteVisibility->value : (string) $announcement->websiteVisibility;

        return self::written($announcement->title, $announcement->body, $website, $time->forField($announcement->endsAt), $startEditable ? $time->forField($announcement->startsAt) : null);
    }

    /**
     * What the form sends, written as {@see drawn()} writes the fields as drawn.
     *
     * @param  Request  $request  The form.
     */
    private static function typed(Request $request): string
    {
        $starts = $request->request->has(AnnouncementInput::STARTS) ? FormInput::text($request, AnnouncementInput::STARTS) : null;

        return self::written(FormInput::text($request, 'title'), FormInput::text($request, 'body'), FormInput::text($request, AnnouncementInput::WEBSITE), FormInput::text($request, AnnouncementInput::ENDS), $starts);
    }

    /**
     * The fields written as one text to compare, the body's line breaks as one, since a browser sends a text
     * area's breaks as two characters.
     *
     * @param  string  $title  The title.
     * @param  string  $body  The body.
     * @param  string  $website  The website's choice.
     * @param  string  $ends  Ends, as its field holds it.
     * @param  ?string  $starts  Starts, as its field holds it; null where it is not drawn to be changed.
     */
    private static function written(string $title, string $body, string $website, string $ends, ?string $starts): string
    {
        return json_encode([$title, str_replace("\r\n", "\n", $body), $website, $ends, $starts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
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
        return $this->outcome->refusedShown($request, $fault, self::FORM, $form);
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
