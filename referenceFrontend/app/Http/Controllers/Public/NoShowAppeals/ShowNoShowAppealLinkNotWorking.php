<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\NoShowAppeals;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /noShowAppeals/notWorking`: the page a no-show's appeal link leads to when it no longer stands
 * (docs/design.md EVT-22, SEC-32), whatever the cause: an appeal was sent with it, its last day passed, the
 * no-show was excused, or it was never one. It calls nothing, says that a person who already appealed will
 * be told, and offers to sign in to see it.
 */
final readonly class ShowNoShowAppealLinkNotWorking
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('public.noShowAppeals.notWorking')->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
