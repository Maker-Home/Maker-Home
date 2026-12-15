<?php

declare(strict_types=1);

namespace App\Http\Controllers\Events;

use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarQuery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /sessions`: the old address of the calendar's own page. The home has the calendar at its centre and
 * covers classes and events, so this address leads there: to the member's home for a person signed in,
 * and to the visitor's home for anyone else, with what the address asked of the calendar (a view, a month,
 * a filter) kept, and nothing else of it.
 */
final readonly class RedirectToHome
{
    /**
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The homes' addresses.
     */
    public function __construct(
        private SignedInSession $session,
        private UrlGenerator $urls,
    ) {}

    /**
     * The way to the home.
     *
     * @param  Request  $request  The request, whose address may ask the calendar for a view, a month and a filter.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $home = $this->session->isSignedIn() ? $this->urls->route('portal.home') : $this->urls->to('/').'/';

        return new RedirectResponse(CalendarQuery::fromQuery($request->query())->link($home), 302);
    }
}
