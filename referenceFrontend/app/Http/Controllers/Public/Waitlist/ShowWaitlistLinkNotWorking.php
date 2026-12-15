<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Waitlist;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /waitlist/notWorking`: the page a waiting list's link leads to when it does not work
 * (docs/design.md EVT-31, SEC-32): the place has ended, its session has, or it was never a link. It says so,
 * in the API's own words where the API gave a reason this frontend may show, such as a wait, and leads to
 * the sessions. The secret names no place this page could name.
 */
final readonly class ShowWaitlistLinkNotWorking
{
    /** The page's title. */
    public const string TITLE = 'This link does not work';

    /** What the page says. */
    public const string WORDS = 'This link no longer works.';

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
        return new Response($this->views->make('public.waitlist.notWorking', [
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
