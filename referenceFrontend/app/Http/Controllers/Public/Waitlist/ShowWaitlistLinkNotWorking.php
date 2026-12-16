<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Waitlist;

use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page a waiting list's link answers with, at the link's own address, when it does not work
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
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     *
     * @param  ?ShownRefusal  $refusal  The API's refusal of the link, in its words, where it gave one this frontend may show; null for none.
     */
    public function __invoke(?ShownRefusal $refusal = null): Response
    {
        return new Response($this->views->make('public.waitlist.notWorking', [
            'refusal' => $refusal,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
