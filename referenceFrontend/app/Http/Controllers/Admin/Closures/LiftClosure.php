<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\LiftClosureRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures/{closureId}/reopening`: lift a closure, with the reopening announcement
 * (liftClosure, docs/design.md EVT-27), from its confirm, and go back to the closure's page, which the
 * modal redraws in place and which says so once. Ends is read again as the confirm read it
 * ({@see AnnouncementInput::toReopening()}). The form's one idempotency key goes with it, and the closure's
 * version tag the form was drawn with ({@see RecordTags}). The API asks for a recent reauthentication:
 * the browser then goes to that dialog, whose one answer sends this form again as it was
 * ({@see FormOutcome::refused()}). A refusal, a save made since by someone else among them, goes back to
 * the form in the API's words, with what was typed and ticked put back, and nothing is lifted. The
 * confirm's Back is sent here too (`press` = {@see self::BACK}): it lifts nothing, and draws the form again
 * with what was typed and the same key.
 */
final readonly class LiftClosure
{
    /** The form's name, which its refusal names. */
    public const string FORM = 'liftClosure';

    /** The confirm's press that goes back to the form. */
    public const string BACK = 'back';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the closure's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  ShowLiftClosure  $form  The form, drawn again by Back.
     * @param  OrganizationTime  $time  Reads Ends.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private ShowLiftClosure $form,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Lift it, or, for Back, draw the form again.
     *
     * @param  Request  $request  The confirm's form ({@see AnnouncementInput}), with the form's `idempotencyKey`,
     *                            the closure's tag and, where Back was pressed, `press`.
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(Request $request, string $closureId): RedirectResponse|Response
    {
        $input = AnnouncementInput::fromFields($request->request->all());
        if (FormInput::sent($request, 'press') === self::BACK) {
            return $this->form->page($request, $closureId, $input, RecordTags::sent($request));
        }
        $reopening = $input->toReopening($this->time);
        if ($reopening instanceof ShownRefusal) {
            return ReviewLiftClosure::back($request, $this->feedback, $this->urls, $closureId, $reopening);
        }
        $form = $this->urls->route('admin.closures.reopening', ['closureId' => $closureId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'liftClosure', self::FORM, $form);
        }
        $lifted = $this->api->liftClosure($closureId, new LiftClosureRequest($reopening), $input->idempotencyKey, $etag);
        if ($lifted instanceof Refusal) {
            return $this->outcome->refused($request, $lifted, 'liftClosure', self::FORM, $form, ['closureId' => $closureId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.closures.show', ['closureId' => $closureId]), 'Closure lifted');
    }
}
