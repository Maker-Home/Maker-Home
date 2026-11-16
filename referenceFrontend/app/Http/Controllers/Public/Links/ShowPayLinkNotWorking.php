<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /pay/notWorking`: the page a pay link leads to when it does not work (docs/design.md SEC-32,
 * PAY-24): it ran out, what it paid is paid already, or it was never one. It says so in the API's own
 * words where the API gave a reason this frontend may show, such as a wait, and offers to sign in, where
 * what is owed can be paid on the Payments page.
 */
final readonly class ShowPayLinkNotWorking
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
        return new Response($this->views->make('public.links.payNotWorking', [
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
