<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/announcements/review`: the confirm before an announcement is posted (docs/design.md
 * MSG-12), from the form's Post. It names each tick in plain words ({@see AnnouncementWords::confirmLines()})
 * with the title, and carries the whole form, its idempotency key included, as hidden fields to Post,
 * which posts it, or whose Back draws the form again ({@see PostAnnouncement}). Nothing is asked of the
 * API here, and nothing is sent. It is drawn as a form's own page, so the modal that held the form shows it
 * in the form's place.
 */
final readonly class ReviewAnnouncement
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Factory $views,
    ) {}

    /**
     * The confirm.
     *
     * @param  Request  $request  The form ({@see AnnouncementInput}).
     */
    public function __invoke(Request $request): Response
    {
        $input = AnnouncementInput::fromFields($request->request->all());

        return new Response($this->views->make('admin.announcements.review', [
            'input' => $input,
            'lines' => AnnouncementWords::confirmLines($input),
        ])->render());
    }
}
