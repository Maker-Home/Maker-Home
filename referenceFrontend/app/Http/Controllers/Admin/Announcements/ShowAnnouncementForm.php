<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Announcements\AnnouncementTransports;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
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
 * works. It is a new record's page that is its form, under the record head with Back alone to Announcements
 * and Post where Save stands, drawn disabled with the kit's words, with every field, for a person who may not
 * post announcements. The form carries one idempotency key, which its review carries on to the press that
 * posts, so a second press posts nothing. Post leads to the review ({@see ReviewAnnouncement}). The review's
 * Back, a fault the review found in Starts or Ends, a refusal of the post, and the dialog that confirms it is
 * the person cancelled, draw it again with what was typed and the key it had.
 */
final readonly class ShowAnnouncementForm
{
    /** The id of the page's form, which the head's Post sends. */
    public const string FORM_ID = 'announcementNewForm';

    /** The page's title. */
    public const string TITLE = 'New announcement';

    /**
     * @param  AnnouncementTransports  $transports  The transports, with their ticks.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  ClockInterface  $clock  The moment Starts is filled with.
     * @param  OrganizationTime  $time  The organization's time, in which Starts is filled.
     * @param  CurrentPerson  $person  Whether the person may post announcements.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private AnnouncementTransports $transports,
        private IdempotencyKeys $keys,
        private Factory $views,
        private ClockInterface $clock,
        private OrganizationTime $time,
        private CurrentPerson $person,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $this->person->token();
        $old = $request->old();

        return $this->page($request, is_array($old) && $old !== [] ? AnnouncementInput::fromFields($old) : null);
    }

    /**
     * The form, with the ticks as they were chosen and the key it carries.
     *
     * @param  Request  $request  The request.
     * @param  ?AnnouncementInput  $typed  What was typed and ticked, kept after a refusal or brought back from
     *                                     the review; null for a form opened afresh. Its key is kept where
     *                                     it was brought back, where a refusal of this form was drawn, since
     *                                     a refused post is not kept by the server, or where the dialog that
     *                                     confirms it is the person was cancelled.
     */
    public function page(Request $request, ?AnnouncementInput $typed): Response
    {
        $refused = $request->session()->get(AdminFeedback::REFUSAL);
        $again = $request->isMethod('POST') || AdminFeedback::formOf(is_array($refused) ? $refused : null) === PostAnnouncement::FORM
            || $request->session()->get(AdminFeedback::SENT_BACK) === PostAnnouncement::FORM;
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
            'steps' => Steps::backAlone($this->urls->route(AnnouncementList::ROUTE), ListAnnouncements::TITLE),
            'saveWhyOff' => $this->person->mayCall('postAnnouncement') ? null : NoPermission::WORDS,
        ])->render());
    }
}
