<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/announcements/new`: post an announcement, from its review (docs/design.md MSG-12,
 * postAnnouncement), and go to its page. It is the New page's own address, which GET opens as that page, so
 * the dialog that confirms it is the person is drawn over the New page, and its Cancel draws that page with
 * what was typed and the same key. Starts and Ends are read again as the review read them
 * ({@see AnnouncementInput::toPost()}). The form's one idempotency key goes with it, so a second press, a
 * reload of the review, or the form sent again after the dialog, is answered as the first and sends nothing
 * twice. The API asks for a recent reauthentication: the browser then goes to that dialog, whose one answer
 * sends this form again as it was ({@see FormOutcome::refused()}). A refusal goes back to the New page in the
 * API's words, with what was typed and ticked put back, and nothing is posted. The review's Back is sent
 * here too (`press` = {@see self::BACK}): it posts nothing, and draws the New page again with what was typed
 * and the same key.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class PostAnnouncement
{
    /** The form's name on its page. */
    public const string FORM = 'announcement';

    /** The confirm's press that goes back to the form. */
    public const string BACK = 'back';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the announcement's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  ShowAnnouncementForm  $form  The form, drawn again by Back.
     * @param  OrganizationTime  $time  Reads Starts and Ends.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private ShowAnnouncementForm $form,
        private OrganizationTime $time,
    ) {}

    /**
     * Post it, or, for Back, draw the form again.
     *
     * @param  Request  $request  The confirm's form ({@see AnnouncementInput}), with the form's `idempotencyKey`
     *                            and, where Back was pressed, `press`.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $input = AnnouncementInput::fromFields($request->request->all());
        if (FormInput::sent($request, 'press') === self::BACK) {
            return $this->form->page($request, $input);
        }
        $post = $input->toPost($this->time);
        if ($post instanceof ShownRefusal) {
            return ReviewAnnouncement::back($request, $this->outcome, $this->urls, $post);
        }
        $posted = $this->api->postAnnouncement($post, $input->idempotencyKey);
        if ($posted instanceof Refusal) {
            return $this->outcome->refused($request, $posted, 'postAnnouncement', self::FORM, $this->urls->route('admin.announcements.create'), []);
        }

        return $this->outcome->to($this->urls->route('admin.announcements.show', ['announcementId' => $posted->id]));
    }
}
