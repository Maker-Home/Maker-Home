<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\LiftClosureRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures/{closureId}/reopening/new`: lift a closure, with the reopening announcement
 * (liftClosure, docs/design.md EVT-27), from its review, and go to the closure's page, which says so
 * once. Every address it leads to keeps the place the closure's page was opened from ({@see self::kept()}).
 * Ends is read again as the review read it
 * ({@see AnnouncementInput::toReopening()}). The form's one idempotency key goes with it, and the closure's
 * version tag the form was drawn with ({@see RecordTags}). The API asks for a recent reauthentication:
 * the review's press is sent to the act's page's own address, so the dialog is drawn over the act's page,
 * the place it was opened from kept; its one answer sends this form again as it was, and its Cancel draws
 * the act's page with what was typed ({@see FormOutcome::refused()}). A refusal, a save made since by someone else among them, goes back to
 * the act's page in the API's words, with what was typed and ticked put back, and nothing is lifted. The
 * review's Back is sent here too (`press` = {@see self::BACK}): it lifts nothing, and draws the act's page
 * again with what was typed and the same key.
 */
final readonly class LiftClosure
{
    /** The form's name, which its refusal names. */
    public const string FORM = 'liftClosure';

    /** The review's press that goes back to the act's page. */
    public const string BACK = 'back';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the closure's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  ShowLiftClosure  $form  The form, drawn again by Back.
     * @param  OrganizationTime  $time  Reads Ends.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private ShowLiftClosure $form,
        private OrganizationTime $time,
    ) {}

    /**
     * Lift it, or, for Back, draw the act's page again.
     *
     * @param  Request  $request  The review's form ({@see AnnouncementInput}), with the form's `idempotencyKey`,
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
            return ReviewLiftClosure::back($request, $this->outcome, $this->urls, $closureId, $reopening);
        }
        $kept = self::kept($request);
        $form = $this->urls->route('admin.closures.reopening', ['closureId' => $closureId, ...$kept]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'liftClosure', self::FORM, $form);
        }
        $lifted = $this->api->liftClosure($closureId, new LiftClosureRequest($reopening), $input->idempotencyKey, $etag);
        if ($lifted instanceof Refusal) {
            return $this->outcome->refused($request, $lifted, 'liftClosure', self::FORM, $form, ['closureId' => $closureId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.closures.show', ['closureId' => $closureId, ...$kept]), 'Closure lifted');
    }

    /**
     * The place the closure's page was opened from, to keep in each address the review's press leads to: as
     * the press's query carries it ({@see OpenedFrom::kept()}), or, where the query carries none, as the
     * review's form carries it among its fields, since the form sent again after the dialog that confirms it
     * is the person comes to the bare address. It is passed on only as a query value, and believed only where
     * a page reads it as its way back.
     *
     * @param  Request  $request  The review's press, or the form sent again after the dialog.
     * @return array<string, string>
     */
    public static function kept(Request $request): array
    {
        $kept = OpenedFrom::kept($request);
        $sent = FormInput::filled($request, ListAddress::FIELD);
        if ($kept !== [] || $sent === null || strlen($sent) > ListAddress::LENGTH) {
            return $kept;
        }

        return [ListAddress::FIELD => $sent];
    }
}
