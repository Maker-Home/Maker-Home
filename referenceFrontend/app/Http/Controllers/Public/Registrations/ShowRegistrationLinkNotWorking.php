<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /registrations/notWorking`: the page a registration's link leads to when it does not work
 * (docs/design.md SEC-32, EVT-4): the session has ended, the link was used up, or it was never one. It says
 * so in the API's own words where the API gave a reason this frontend may show, such as a wait, and
 * offers to sign in, where a person whose address is confirmed sees their registrations.
 */
final readonly class ShowRegistrationLinkNotWorking
{
    /** The page's title. */
    public const string TITLE = 'This link does not work';

    /**
     * @param  Session  $session  The refusal the landing left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('public.registrations.notWorking', [
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
