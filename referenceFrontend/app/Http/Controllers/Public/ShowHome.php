<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\Admin\OrganizationTime;
use App\Services\SignIn\SignedInSession;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * `GET /`: the visitor's home, the first page of the public area (docs/design.md section 5.4, EVT-2):
 * the organization's name as readOrganization answers it (OPS-9), the calendar at the page's centre, and
 * a card that leads members in. No operation answers events yet, so the calendar says nothing is on it;
 * nothing is made up. A person signed in here is sent on to the member's home, which has the same
 * calendar and what is theirs beside it.
 */
final readonly class ShowHome
{
    /**
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private SignedInSession $session,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page, or the member's home for a person signed in.
     */
    public function __invoke(): View|RedirectResponse
    {
        if ($this->session->isSignedIn()) {
            return new RedirectResponse($this->urls->route('portal.home'), 303);
        }

        return $this->views->make('public.home', ['organizationName' => $this->organization->name()]);
    }
}
