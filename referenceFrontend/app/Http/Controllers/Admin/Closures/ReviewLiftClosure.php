<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Http\Controllers\Admin\Announcements\AnnouncementWords;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Closures\ClosurePages;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures/{closureId}/reopening/review`: the confirm before a closure is lifted
 * (docs/design.md EVT-27), from the form's press. Ends is read first ({@see AnnouncementInput::toReopening()}):
 * where it cannot be read, or is empty, the form is drawn again with what was typed, the same key and the
 * fault beside Ends, and no confirm. Otherwise it names the reopening announcement's title, says until
 * when it is shown and names each tick ({@see AnnouncementWords::confirmLines()}), and carries the whole
 * form, its idempotency key and the closure's version tag included, as hidden fields to Lift the closure
 * ({@see LiftClosure}), whose Back draws the form again. Nothing is asked of the API here but the
 * organization's time. It is drawn as a form's own page, so the modal that held the form shows it in the
 * form's place.
 */
final readonly class ReviewLiftClosure
{
    /**
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  Reads Ends, and says it.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     * @param  UrlGenerator  $urls  The form.
     */
    public function __construct(
        private Factory $views,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * The confirm, or the form again with its fault.
     *
     * @param  Request  $request  The form ({@see AnnouncementInput}), with the closure's tag.
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(Request $request, string $closureId): Response|RedirectResponse
    {
        $input = AnnouncementInput::fromFields($request->request->all());
        $reopening = $input->toReopening($this->time);
        if ($reopening instanceof ShownRefusal) {
            return self::back($request, $this->feedback, $this->urls, $closureId, $reopening);
        }

        return new Response($this->views->make('admin.closures.liftReview', [
            'closureId' => $closureId,
            'input' => $input,
            'etag' => RecordTags::sent($request) ?? '',
            'lines' => AnnouncementWords::confirmLines($input, null, $this->time->show($reopening->endsAt)),
        ])->render());
    }

    /**
     * Back to the form with a fault found before anything was asked of the API, with what was typed, each
     * field it names named as the operation names the announcement's (`announcement.endsAt`).
     *
     * @param  Request  $request  The form.
     * @param  AdminFeedback  $feedback  Where the fault is kept for the form.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  string  $closureId  The closure's id.
     * @param  ShownRefusal  $fault  The fault.
     */
    public static function back(Request $request, AdminFeedback $feedback, UrlGenerator $urls, string $closureId, ShownRefusal $fault): RedirectResponse
    {
        $fields = [];
        foreach ($fault->fields as $field => $message) {
            $fields[ClosurePages::ANNOUNCEMENT.$field] = $message;
        }
        $feedback->refused(new ShownRefusal($fault->code, $fault->message, $fields, $fault->permission), LiftClosure::FORM);
        $request->flashExcept(['_token']);

        return new RedirectResponse($urls->route('admin.closures.reopening', ['closureId' => $closureId]), 303);
    }
}
