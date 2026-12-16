<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page a session walk-in code answers with, at its own address, when it no longer works
 * (docs/design.md EVT-40): it ran out, another person used it, it was never one. It calls nothing.
 */
final readonly class ShowWalkInNotWorking
{
    /** The page's title. */
    public const string TITLE = 'This code no longer works.';

    /** What the person does. */
    public const string WHAT_TO_DO = 'Ask the instructor for a new one.';

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('public.sessions.walkInNotWorking')->render());
    }
}
