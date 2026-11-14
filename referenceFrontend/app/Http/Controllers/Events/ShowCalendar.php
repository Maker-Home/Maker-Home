<?php

declare(strict_types=1);

namespace App\Http\Controllers\Events;

use App\Services\Admin\OrganizationTime;
use App\Services\SignIn\SignedInSession;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /events`: the calendar of classes and events as a page (docs/design.md EVT-2): the coming weeks
 * as a list, a month or a week, filtered by chips that are links (<x-calendar>). A visitor sees it in
 * the public layout under the organization's name (OPS-9); a person signed in sees it in the member's
 * layout, with the chips only a member has. No operation answers events yet, so the calendar is drawn
 * with none and says nothing is on it; none is made up.
 */
final readonly class ShowCalendar
{
    /**
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name, for a visitor's page.
     */
    public function __construct(
        private Factory $views,
        private SignedInSession $session,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        $signedIn = $this->session->isSignedIn();

        return $this->views->make('events.index', [
            'signedIn' => $signedIn,
            'organizationName' => $signedIn ? null : $this->organization->name(),
        ]);
    }
}
