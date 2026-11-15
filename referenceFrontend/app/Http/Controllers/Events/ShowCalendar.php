<?php

declare(strict_types=1);

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Public\ShowHome;
use App\Services\Admin\OrganizationTime;
use App\Services\Calendar\CalendarFeed;
use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarHeadline;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /events`: the calendar of classes and events as a page (docs/design.md EVT-2): the headline block in
 * the organization's own words, then the coming weeks as a list, a month or a week, filtered by chips
 * that are links, as the server lists them for the caller (App\Services\Calendar\CalendarFeed). A visitor
 * sees it in the public layout under the organization's name (OPS-9), and the page may be kept for a
 * minute at most, as the visitor's home may; a person signed in sees it in the member's layout, with the
 * events for members and their own price as the server answers them, and the page is not stored
 * (App\Http\Middleware\MarkNoStore).
 */
final readonly class ShowCalendar
{
    /**
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name and its words for the headline.
     * @param  CalendarFeed  $calendar  The calendar.
     * @param  UrlGenerator  $urls  The page's own address.
     */
    public function __construct(
        private Factory $views,
        private SignedInSession $session,
        private OrganizationTime $organization,
        private CalendarFeed $calendar,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose address asks the calendar for a view, a month and a filter.
     */
    public function __invoke(Request $request): Response
    {
        $signedIn = $this->session->isSignedIn();
        $name = $this->organization->name();
        $page = $this->views->make('events.index', [
            'signedIn' => $signedIn,
            'organizationName' => $signedIn ? null : $name,
            'headline' => CalendarHeadline::of($this->organization->organization(), $name),
            'calendar' => $this->calendar->shown($request->query(), $this->urls->route('events')),
        ])->render();

        return new Response($page, 200, $signedIn ? [] : ['Cache-Control' => ShowHome::CACHE_CONTROL]);
    }
}
