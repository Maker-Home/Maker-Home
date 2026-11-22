<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Announcements\AnnouncementTransports;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/announcements/new`: the form of a new announcement (docs/design.md MSG-12): its title; its
 * body, with the marks it may use; Starts, filled with now in the organization's time to the minute, with
 * the value it was drawn with beside it; Ends, empty; Website, Everyone or Signed in only, Signed in only
 * chosen; and Send to: each message transport that is on, by its name, as `listMessageTransports` answers,
 * with a tick for email and for text where it carries them, and for one that posts to shared places a tick
 * for each place `listSharedPlaces` lists now and, under Persistent places, a tick for each of those it
 * lists with a `persistentMost` ({@see AnnouncementTransports}). Where the transports, or one transport's
 * places, cannot be read, the form says so in the server's words in their place and the rest of it still
 * works. The form carries one idempotency key, which its confirm carries on to the press that posts, so a
 * second press posts nothing. Post opens the confirm ({@see ReviewAnnouncement}). The list opens it in a
 * modal, and it is a page of its own with script off. The confirm's Back, and a fault the confirm found in
 * Starts or Ends, draw it again with what was typed and the key it had.
 */
final readonly class ShowAnnouncementForm
{
    /**
     * @param  AnnouncementTransports  $transports  The transports, with their ticks.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  ClockInterface  $clock  The moment Starts is filled with.
     * @param  OrganizationTime  $time  The organization's time, in which Starts is filled.
     */
    public function __construct(
        private AnnouncementTransports $transports,
        private IdempotencyKeys $keys,
        private Factory $views,
        private ClockInterface $clock,
        private OrganizationTime $time,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $old = $request->old();

        return $this->page($request, is_array($old) && $old !== [] ? AnnouncementInput::fromFields($old) : null);
    }

    /**
     * The form, with the ticks as they were chosen and the key it carries.
     *
     * @param  Request  $request  The request.
     * @param  ?AnnouncementInput  $typed  What was typed and ticked, kept after a refusal or brought back from
     *                                     the confirm; null for a form opened afresh. Its key is kept where
     *                                     it was brought back, or where a refusal of this form was drawn,
     *                                     since a refused post is not kept by the server.
     */
    public function page(Request $request, ?AnnouncementInput $typed): Response
    {
        $refused = $request->session()->get(AdminFeedback::REFUSAL);
        $again = $request->isMethod('POST') || AdminFeedback::formOf(is_array($refused) ? $refused : null) === PostAnnouncement::FORM;
        $kept = $typed !== null && preg_match('/^[0-9a-f]{32}$/', $typed->idempotencyKey) === 1 && $again ? $typed->idempotencyKey : null;
        $transports = $this->transports->read();
        $now = $this->time->forField($this->clock->now());

        return new Response($this->views->make('admin.announcements.form', [
            'typed' => $typed,
            'startsAt' => $typed === null ? $now : $typed->startsAt,
            'startsAtShown' => $typed === null ? $now : $typed->startsAtShown,
            'endsAt' => $typed === null ? '' : $typed->endsAt,
            'website' => AnnouncementWebsiteVisibility::SignedIn,
            'transports' => is_array($transports) ? $transports : [],
            'transportsRefused' => is_array($transports) ? null : $transports,
            'idempotencyKey' => $kept ?? $this->keys->forForm($request, PostAnnouncement::FORM),
        ])->render());
    }
}
