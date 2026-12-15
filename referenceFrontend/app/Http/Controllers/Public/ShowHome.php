<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Public\Lists\JoinCard;
use App\Http\Controllers\Public\Lists\JoinCards;
use App\Services\Admin\OrganizationTime;
use App\Services\Announcements\HomeAnnouncements;
use App\Services\Calendar\CalendarFeed;
use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarHeadline;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /`: the visitor's home, the first page of the public area (docs/design.md section 5.4, EVT-2):
 * the headline block in the organization's own words as readOrganization answers them (OPS-9), the
 * Announcements card above the calendar, with the newest announcements shown on the website
 * ({@see HomeAnnouncements}, read in one call that carries no token), the
 * calendar at the page's centre as the server lists it for a visitor (App\Services\Calendar\CalendarFeed),
 * a card that leads members in, and under it the card a visitor joins a mailing list from (MSG-3,
 * {@see JoinCards}), where a list is open to the public and its read was answered. Now that it shows
 * seats it may be kept for a minute at most. A person signed in here is sent on to the member's home,
 * which has the same calendar and what is theirs beside it. Each line of the calendar leads to the
 * session's own page, a page of its own.
 */
final readonly class ShowHome
{
    /** How long the page may be kept: a minute at most, since it shows how the seats stand. */
    public const string CACHE_CONTROL = 'max-age=60, private';

    /**
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  CalendarFeed  $calendar  The calendar.
     * @param  JoinCards  $lists  The card a visitor joins a mailing list from.
     * @param  HomeAnnouncements  $announcements  The Announcements card.
     */
    public function __construct(
        private Factory $views,
        private SignedInSession $session,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private CalendarFeed $calendar,
        private JoinCards $lists,
        private HomeAnnouncements $announcements,
    ) {}

    /**
     * The page, or the member's home for a person signed in.
     *
     * @param  Request  $request  The request, whose address asks the calendar for a view, a month and a filter.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        if ($this->session->isSignedIn()) {
            return new RedirectResponse($this->urls->route('portal.home'), 303);
        }
        // The page's reads go out together (codingStandards.md, Pages): the announcements, the lists and the
        // calendar's categories with the organization in the first round, which the calendar sends when it
        // needs the organization's zone, and the sessions with the busy times in the second.
        $this->announcements->ask();
        $this->lists->ask();
        $this->calendar->ask($request->query());
        $name = $this->organization->name();
        $lists = $this->lists->lists();

        return new Response($this->views->make('public.home', [
            'organizationName' => $name,
            'headline' => CalendarHeadline::of($this->organization->organization(), $name),
            'announcements' => $this->announcements->shown(),
            'calendar' => $this->calendar->shown($request->query(), $this->urls->to('/').'/'),
            'joinCard' => $this->lists->card($request, is_string($lists) ? [] : $lists, JoinCard::FROM_HOME),
        ])->render(), 200, ['Cache-Control' => self::CACHE_CONTROL]);
    }
}
