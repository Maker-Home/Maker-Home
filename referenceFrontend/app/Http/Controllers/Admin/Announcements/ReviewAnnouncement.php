<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\Omitted;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\AnswersWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/announcements/review`: the confirm before an announcement is posted (docs/design.md
 * MSG-12), from the form's Post. Starts and Ends are read first ({@see AnnouncementInput::toPost()}): where
 * one cannot be read, or Ends is empty, the form is drawn again with what was typed, the same key and the
 * fault beside its field, and no confirm. Otherwise it says when it is shown and names each tick in plain
 * words ({@see AnnouncementWords::confirmLines()}) with the title, and carries the whole form, its
 * idempotency key included, as hidden fields to Post, which posts it, or whose Back draws the form again
 * ({@see PostAnnouncement}). Nothing is asked of the API here but the organization's time, and nothing is
 * sent. It is drawn as a form's own page, so the modal that held the form shows it in the form's place.
 */
#[AnswersWith(PageReason::FlowStep)]
final readonly class ReviewAnnouncement
{
    /**
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  Reads Starts and Ends, and says them.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The form.
     */
    public function __construct(
        private Factory $views,
        private OrganizationTime $time,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The confirm, or the form again with its fault.
     *
     * @param  Request  $request  The form ({@see AnnouncementInput}).
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $input = AnnouncementInput::fromFields($request->request->all());
        $post = $input->toPost($this->time);
        if ($post instanceof ShownRefusal) {
            return self::back($request, $this->outcome, $this->urls, $post);
        }

        return new Response($this->views->make('admin.announcements.review', [
            'input' => $input,
            'lines' => AnnouncementWords::confirmLines($input, $post->startsAt instanceof Omitted ? null : $this->time->show($post->startsAt), $this->time->show($post->endsAt)),
        ])->render());
    }

    /**
     * Back to the form with a fault found before anything was asked of the API, with what was typed.
     *
     * @param  Request  $request  The form.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  ShownRefusal  $fault  The fault.
     */
    public static function back(Request $request, FormOutcome $outcome, UrlGenerator $urls, ShownRefusal $fault): RedirectResponse
    {
        return $outcome->refusedShown($request, $fault, PostAnnouncement::FORM, $urls->route('admin.announcements.create'));
    }
}
