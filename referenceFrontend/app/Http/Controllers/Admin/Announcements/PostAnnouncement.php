<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `POST /admin/announcements`: post an announcement, from its confirm (docs/design.md MSG-12,
 * postAnnouncement), and go to its page. The form's one idempotency key goes with it, so a second press,
 * or the form sent again after the dialog that confirms it is you, is answered as the first and sends
 * nothing twice. The API asks for a recent reauthentication: the browser then goes to that dialog, whose
 * one answer sends this form again as it was ({@see FormOutcome::refused()}). A refusal goes back to the
 * form in the API's words, with what was typed and ticked put back, and nothing is posted. The confirm's
 * Back is sent here too (`press` = {@see self::BACK}), so the modal, which sends a form to its own address,
 * takes it: it posts nothing, and draws the form again with what was typed and the same key.
 */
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
     * @param  ClockInterface  $clock  The moment of the post.
     * @param  OrganizationTime  $time  The organization's time zone, whose days the post's end keeps to.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private ShowAnnouncementForm $form,
        private ClockInterface $clock,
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
        $posted = $this->api->postAnnouncement($input->toPost($this->clock->now(), $this->time->zone()), $input->idempotencyKey);
        if ($posted instanceof Refusal) {
            return $this->outcome->refused($request, $posted, 'postAnnouncement', self::FORM, $this->urls->route('admin.announcements.create'), []);
        }

        return $this->outcome->done($request, $this->urls->route('admin.announcements.show', ['announcementId' => $posted->id]), 'Posted.');
    }
}
