<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page a pay link answers with, at the link's own address, when it does not work (docs/design.md SEC-32,
 * PAY-24): it ran out, what it paid is paid already, or it was never one. It says so in the API's own
 * words where the API gave a reason this frontend may show, such as a wait, and offers to sign in, where
 * what is owed can be paid on the Billing page.
 */
final readonly class ShowPayLinkNotWorking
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
        return new Response($this->views->make('public.links.payNotWorking', [
            'refusal' => $refusal,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
