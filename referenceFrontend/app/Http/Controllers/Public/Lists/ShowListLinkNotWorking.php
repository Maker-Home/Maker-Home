<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /lists/notWorking`: the page a mailing list's link leads to when it does not work (docs/design.md
 * SEC-32, MSG-5): it ran out, the sign-up it confirmed is confirmed already, or it was never one. It says
 * so in the API's own words where the API gave them, and offers to sign in, where a member chooses their
 * lists on the Mailing lists page.
 */
final readonly class ShowListLinkNotWorking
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
        return new Response($this->views->make('public.lists.notWorking', [
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
