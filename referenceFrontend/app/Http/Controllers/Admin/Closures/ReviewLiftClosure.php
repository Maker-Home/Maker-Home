<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\Enums\PageReason;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Http\Controllers\Admin\Announcements\AnnouncementWords;
use App\Services\Admin\Closures\ClosurePages;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures/{closureId}/reopening/review`: the review before a closure is lifted
 * (docs/design.md EVT-27), from the press of the act's page that lifts it ({@see ShowLiftClosure}). Ends is
 * read first ({@see AnnouncementInput::toReopening()}): where it cannot be read, or is empty, the act's page
 * is drawn again with what was typed, the same key and the
 * fault beside Ends, and no review. Otherwise it names the reopening announcement's title, says until
 * when it is shown and names each tick ({@see AnnouncementWords::confirmLines()}), and carries the whole
 * form, its idempotency key and the closure's version tag included, as hidden fields to Lift the closure
 * ({@see LiftClosure}), whose Back draws the form again. Nothing is asked of the API here but the
 * organization's time. It is a step of the act, drawn as a page of its own, and keeps the place the
 * closure's page was opened from ({@see OpenedFrom::kept()}), in its form's address and among its fields
 * ({@see LiftClosure::kept()}). A press made by a person known not to be allowed to lift it, which the act's
 * page draws disabled, draws no review: it goes back to the act's page with the words the disabled control
 * says ({@see FormOutcome::notPermitted()}).
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class ReviewLiftClosure
{
    /**
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  Reads Ends, and says it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The act's page.
     * @param  CurrentPerson  $person  Whether the person is known not to be allowed to lift it.
     */
    public function __construct(
        private Factory $views,
        private OrganizationTime $time,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private CurrentPerson $person,
    ) {}

    /**
     * The review, or the act's page again with its fault.
     *
     * @param  Request  $request  The form ({@see AnnouncementInput}), with the closure's tag.
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(Request $request, string $closureId): Response|RedirectResponse
    {
        if ($this->person->knownNotPermitted('liftClosure')) {
            return $this->outcome->notPermitted($request, LiftClosure::FORM, $this->urls->route('admin.closures.reopening', ['closureId' => $closureId, ...OpenedFrom::kept($request)]));
        }
        $input = AnnouncementInput::fromFields($request->request->all());
        $reopening = $input->toReopening($this->time);
        if ($reopening instanceof ShownRefusal) {
            return self::back($request, $this->outcome, $this->urls, $closureId, $reopening);
        }

        return new Response($this->views->make('admin.closures.liftReview', [
            'closureId' => $closureId,
            'kept' => OpenedFrom::kept($request),
            'input' => $input,
            'etag' => RecordTags::sent($request) ?? '',
            'lines' => AnnouncementWords::confirmLines($input, null, $this->time->show($reopening->endsAt)),
        ])->render());
    }

    /**
     * Back to the act's page with a fault found before anything was asked of the API, with what was typed, each
     * field it names named as the operation names the announcement's (`announcement.endsAt`).
     *
     * @param  Request  $request  The form.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  string  $closureId  The closure's id.
     * @param  ShownRefusal  $fault  The fault.
     */
    public static function back(Request $request, FormOutcome $outcome, UrlGenerator $urls, string $closureId, ShownRefusal $fault): RedirectResponse
    {
        $fields = [];
        foreach ($fault->fields as $field => $message) {
            $fields[ClosurePages::ANNOUNCEMENT.$field] = $message;
        }

        return $outcome->refusedShown($request, new ShownRefusal($fault->code, $fault->message, $fields, $fault->permission), LiftClosure::FORM, $urls->route('admin.closures.reopening', ['closureId' => $closureId, ...LiftClosure::kept($request)]));
    }
}
