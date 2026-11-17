<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /donate/stop/notWorking`: the page a donation's stop link leads to when it does not work
 * (docs/design.md PAY-18, SEC-32), as a pay link's is ({@see ShowPayLinkNotWorking}): the donation is
 * stopped already, the link ran out, or it was never one. It says so in the API's own words where the API
 * gave a reason this frontend may show, and offers to sign in, where a member stops a donation in the Store.
 */
final readonly class ShowStopDonationLinkNotWorking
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
        return new Response($this->views->make('public.donate.stopNotWorking', [
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
