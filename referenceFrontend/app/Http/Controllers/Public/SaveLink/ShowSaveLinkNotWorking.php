<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\SaveLink;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /saveCard/notWorking`: the page a link that saves a card leads to when it does not work
 * (docs/design.md PAY-49, SEC-32), whatever the cause: it ran out, a card was saved already, or it was
 * never one. It calls nothing, says what to do, and offers to sign in, where a card is saved on the
 * Payments page.
 */
final readonly class ShowSaveLinkNotWorking
{
    /** The page's title. */
    public const string TITLE = 'This link no longer works';

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('public.saveLink.notWorking')->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
