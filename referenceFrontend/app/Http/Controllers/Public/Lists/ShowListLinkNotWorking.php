<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page a mailing list's link answers with, at the link's own address, when it does not work (docs/design.md
 * SEC-32, MSG-5): it ran out, the sign-up it confirmed is confirmed already, or it was never one. It says
 * so in the API's own words where the API gave them, and offers to sign in, where a member chooses their
 * lists on the Mailing lists page.
 */
final readonly class ShowListLinkNotWorking
{
    /** The page's title. */
    public const string TITLE = 'This link does not work';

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
        return new Response($this->views->make('public.lists.notWorking', [
            'refusal' => $refusal,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
